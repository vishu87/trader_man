<?php

namespace App\Services;

use App\Models\Company;
use App\Services\Trading\SignalContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * AI research report on ONE company: a fundamental (financial) rating and a technical rating, both out of 10, plus a full report.
 *
 * The model (OpenAI, with web search for the fundamentals) is given our own chart data, the ChartInk signals we received and the Fib levels,
 * and answers with per-parameter scores. The ratings themselves are NOT taken from the model: they are worked out here from those scores
 * with fixed weights, so the numbers are consistent from one review to the next.
 *
 *   Financial = business quality 15, growth 15, profitability / returns 15, balance sheet 15, cash flow / earnings quality 15,
 *               management / governance 10, future growth 10, valuation 5
 *   Technical = long-term trend 25, moving-average alignment 20, momentum 15, volume / accumulation 15, relative strength 15,
 *               support / resistance / risk-reward 10
 *   Overall   = 0.70 × financial + 0.30 × technical
 */
class CompanyReviewer
{
    const PROMPT_VERSION = 'v1';

    const FINANCIAL = [
        'business_quality' => ['Business quality', 15], 'growth' => ['Growth', 15], 'profitability' => ['Profitability & returns', 15],
        'balance_sheet' => ['Balance sheet', 15], 'cash_flow' => ['Cash flow & earnings quality', 15], 'governance' => ['Management & governance', 10],
        'future_growth' => ['Future growth', 10], 'valuation' => ['Valuation', 5],
    ];
    const TECHNICAL = [
        'long_term_trend' => ['Long-term trend', 25], 'ma_alignment' => ['Moving-average alignment', 20], 'momentum' => ['Momentum (RSI / MACD)', 15],
        'volume' => ['Volume & accumulation', 15], 'relative_strength' => ['Relative strength', 15], 'levels' => ['Support / resistance / risk-reward', 10],
    ];
    const ASSESSMENTS = ['Attractive', 'Gradual Accumulation', 'Watchlist', 'Avoid'];

    /** @var callable|null fn(string $system, string $user, array $schema): array{text: string, input_tokens: int, output_tokens: int, model: string} */
    private $llm;

    public function __construct(?callable $llm = null)
    {
        $this->llm = $llm;
    }

    // ─── Is it usable ────────────────────────────────────────────────────────

    /** Reviews always use OpenAI (web search), whatever AI_PROVIDER says for the chart analyst. */
    public static function keySet(): bool { return (bool) config('services.openai.api_key'); }

    public static function modelName(): string { return (string) config('services.openai.model'); }

    public static function band(?float $r): ?string
    {
        if ($r === null) return null;
        return match (true) {
            $r >= 9 => 'Exceptional', $r >= 8 => 'Very strong', $r >= 7 => 'Good', $r >= 6 => 'Moderate', $r >= 5 => 'Weak', default => 'High risk',
        };
    }

    /** Weighted average of 0-10 scores; a parameter the model left out is skipped and the rest re-weighted. */
    public static function weighted(array $scores, array $weights): ?float
    {
        $sum = 0.0; $w = 0.0;
        foreach ($weights as $key => [$label, $weight]) {
            if (isset($scores[$key]) && is_numeric($scores[$key])) {
                $sum += max(0, min(10, (float) $scores[$key])) * $weight;
                $w   += $weight;
            }
        }
        return $w > 0 ? round($sum / $w, 1) : null;
    }

    public static function overall(?float $financial, ?float $technical): ?float
    {
        if ($financial === null && $technical === null) return null;
        if ($financial === null) return $technical;
        if ($technical === null) return $financial;
        return round(0.7 * $financial + 0.3 * $technical, 1);
    }

    // ─── The review ──────────────────────────────────────────────────────────

    /**
     * Run a review, store it and update the company. Throws \RuntimeException with a message fit to show the user.
     *
     * @return array the stored review row as an array (id, ratings, verdict, …)
     */
    public function review(Company $company, string $source = 'manual'): array
    {
        if ($this->llm === null && !self::keySet()) {
            throw new \RuntimeException('OPENAI_API_KEY is not set. Add it to .env (and save the file); if the config is cached run `php artisan config:clear`.');
        }

        $cap = (int) config('services.ai.max_reviews_per_day');
        if ($cap > 0 && DB::table('company_reviews')->where('created_at', '>=', today())->count() >= $cap) {
            throw new \RuntimeException("Daily limit of {$cap} company reviews reached (AI_MAX_REVIEWS_PER_DAY) — it resets tomorrow");
        }

        $call   = $this->llm ?? [$this, 'callOpenAi'];
        $answer = $call(self::systemPrompt(), $this->userPrompt($company), self::schema());

        $data = json_decode((string) $answer['text'], true);
        if (!is_array($data) || !isset($data['financial_scores'], $data['technical_scores'], $data['scorecard'])) {
            throw new \RuntimeException('The AI answer was not in the expected format — try again');
        }

        $fin  = self::weighted(self::scoreMap($data['financial_scores']), self::FINANCIAL);
        $tech = self::weighted(self::scoreMap($data['technical_scores']), self::TECHNICAL);
        if ($fin === null && $tech === null) {
            throw new \RuntimeException('The AI answer had no scores — try again');
        }
        $overall = self::overall($fin, $tech);

        $assessment = (string) ($data['scorecard']['assessment'] ?? '');
        $verdict    = in_array($assessment, self::ASSESSMENTS, true) ? $assessment : null;
        $confidence = (string) ($data['scorecard']['data_confidence'] ?? '') ?: null;

        $data['_ratings'] = ['financial' => $fin, 'technical' => $tech, 'overall' => $overall, 'band' => self::band($overall)];
        $now = now();

        return DB::transaction(function () use ($company, $data, $fin, $tech, $overall, $verdict, $confidence, $answer, $source, $now) {
            $id = DB::table('company_reviews')->insertGetId([
                'com_id' => $company->id, 'financial_rating' => $fin, 'technical_rating' => $tech, 'overall_rating' => $overall,
                'verdict' => $verdict, 'data_confidence' => $confidence,
                'report' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'model' => (string) ($answer['model'] ?? ''), 'input_tokens' => (int) ($answer['input_tokens'] ?? 0), 'output_tokens' => (int) ($answer['output_tokens'] ?? 0),
                'source' => $source, 'created_at' => $now,
            ]);

            $update = ['financial_rating' => $fin, 'technical_rating' => $tech, 'overall_rating' => $overall, 'ai_verdict' => $verdict, 'ai_reviewed_at' => $now];
            $co = $data['company'] ?? [];
            if (!empty($co['name']) && !$company->name)  $update['name'] = mb_substr(trim($co['name']), 0, 255);
            if (!empty($co['sector']))   $update['sector']   = mb_substr(trim($co['sector']), 0, 120);
            if (!empty($co['industry'])) $update['industry'] = mb_substr(trim($co['industry']), 0, 120);
            DB::table('companies')->where('id', $company->id)->update($update);
            Company::flushCache();

            return ['id' => $id, 'financial_rating' => $fin, 'technical_rating' => $tech, 'overall_rating' => $overall, 'verdict' => $verdict, 'data_confidence' => $confidence];
        });
    }

    private static function scoreMap(array $rows): array
    {
        $m = [];
        foreach ($rows as $r) {
            if (isset($r['key']) && isset($r['score']) && is_numeric($r['score'])) $m[$r['key']] = (float) $r['score'];
        }
        return $m;
    }

    // ─── What the model is given ─────────────────────────────────────────────

    /** Our own market data for the company: chart tables + indicators, ChartInk signals, Fib levels. */
    public function technicalPack(Company $company): string
    {
        $out = [];
        $candles = SignalContext::loadCandles($company->id);
        if (count($candles['daily']) >= SignalContext::MIN_DAILY) {
            $close = (float) end($candles['daily'])['close'];
            $out[] = SignalContext::render($company->exchange, $company->symbol, $candles, ['name' => $company->name, 'ltp' => $close, 'max_loss' => 0]);
        } else {
            $out[] = 'OUR CHART DATA: not enough stored candles (' . count($candles['daily']) . ' daily) — technical analysis from our data is UNAVAILABLE; mark the technical items "unverified" and keep the technical rating low-confidence.';
        }

        $signals = DB::table('live_signals')->where('com_id', $company->id)->orderByDesc('triggered_at')->limit(12)->get(['scan_name', 'alert_name', 'triggered_at', 'trigger_price', 'verdict', 'score', 'sector', 'market_cap']);
        if ($signals->isNotEmpty()) {
            $out[] = "CHARTINK / WEBSITE SIGNALS received for this stock (newest first):";
            foreach ($signals as $s) {
                $out[] = '- ' . substr((string) $s->triggered_at, 0, 16) . ' · ' . ($s->scan_name ?: $s->alert_name) . ' · trigger ' . $s->trigger_price
                    . ($s->verdict ? " · our check: {$s->verdict}" . ($s->score !== null ? " ({$s->score})" : '') : '');
            }
        } else {
            $out[] = 'CHARTINK / WEBSITE SIGNALS: none received for this stock.';
        }

        $fibs = DB::table('symbol_fibs')->where('com_id', $company->id)->orderBy('id')->get(['label', 'direction', 'low_price', 'high_price', 'low_date', 'high_date']);
        if ($fibs->isNotEmpty()) {
            $out[] = 'FIBONACCI RETRACEMENTS saved for this stock:';
            foreach ($fibs as $f) {
                $out[] = "- {$f->label} ({$f->direction}): low {$f->low_price} on {$f->low_date}, high {$f->high_price} on {$f->high_date}";
            }
        }

        return implode("\n\n", $out);
    }

    private function userPrompt(Company $c): string
    {
        $head = "Company: {$c->name}" . ($c->name ? '' : '(name unknown — find it)') . "\nListing: {$c->exchange}:{$c->symbol}" . ($c->isin ? "\nISIN: {$c->isin}" : '')
            . ($c->sector ? "\nSector (ours): {$c->sector}" : '') . "\nToday: " . today()->toDateString() . "\n";
        return $head . "\n=== OUR DATA (computed by code from stored candles — treat as accurate) ===\n" . $this->technicalPack($c)
            . "\n\n=== TASK ===\nResearch the fundamentals on the web (company filings / investor relations, NSE / BSE, Screener.in and similar), then produce the full report and the scores as JSON, following the system instructions.";
    }

    public static function systemPrompt(): string
    {
        $fw = implode(', ', array_map(fn ($k) => self::FINANCIAL[$k][0] . ' ' . self::FINANCIAL[$k][1] . '%', array_keys(self::FINANCIAL)));
        $tw = implode(', ', array_map(fn ($k) => self::TECHNICAL[$k][0] . ' ' . self::TECHNICAL[$k][1] . '%', array_keys(self::TECHNICAL)));
        return <<<PROMPT
You are a senior Indian equity research analyst. Produce an institutional-quality research report on ONE listed Indian company for a long-only delivery investor.

Use web search for the fundamentals (annual reports, quarterly results, shareholding pattern, concalls, peers). Our own chart data, signals and Fib levels are given in the user message: base the technical analysis on them (do not invent indicator values we did not give; you may derive RSI, MACD, ADX, OBV from the candle tables if they are not stated, and say they are derived).

Report sections, in this order, each as one entry of "sections" (key = short id): company overview; market snapshot; financial performance (5 years + TTM: revenue, EBITDA, EBITDA margin, PAT, EPS, ROE, ROCE, with 3 / 5-year CAGRs); latest quarter (YoY and QoQ); balance sheet and cash flow (debt, D/E, interest cover, working capital, CFO, capex, FCF); shareholding and governance (promoter holding and pledge, FII / DII trend, auditor, related-party concerns); peer comparison; growth drivers; risks (each low / moderate / high); valuation (P/E, P/B, EV/EBITDA, vs peers and its own history, bear / base / bull fair value); technical analysis (trend, 50 / 200 SMAs, RSI, MACD, ADX, OBV, support and resistance, relative strength, key levels); financial rating; technical rating; overall rating; final verdict. Use tables (headers + rows of text) for numbers and bullets for lists. Be specific with numbers and years.

Scoring (0-10, one decimal, per parameter, with a one-sentence rationale). You give the parameter scores; the ratings are computed from them by fixed weights, so score each parameter honestly on its own.
- Financial parameters (weights): {$fw}.
- Technical parameters (weights): {$tw}.
Overall = 0.70 × financial + 0.30 × technical. Bands: 9-10 Exceptional, 8-8.9 Very strong, 7-7.9 Good, 6-6.9 Moderate, 5-5.9 Weak, below 5 High risk.

Rules:
- Never fabricate. Anything you could not verify must be written as "unverified" and listed in "unverified". Set data_confidence High / Medium / Low accordingly, and score down parameters you could not verify.
- The scorecard's fair_value, accumulation_zone, breakout_entry and invalidation are price levels in ₹ (text, e.g. "₹1,180 – 1,240"); say "n/a" when you cannot support one. "assessment" is exactly one of: Attractive, Gradual Accumulation, Watchlist, Avoid. horizon is the holding period that fits (e.g. "12-24 months").
- company.sector and company.industry: the standard Indian classification (e.g. sector "Information Technology", industry "IT Services").
- List the sources you used (title + url) in "sources".
- Plain text only inside strings (no markdown syntax). Keep each paragraph short.
PROMPT;
    }

    /** The strict JSON schema of the answer. */
    public static function schema(): array
    {
        $str  = ['type' => 'string'];
        $strs = ['type' => 'array', 'items' => $str];
        $num  = ['type' => 'number'];
        $obj  = fn (array $props) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props];
        $scores = fn (array $keys) => ['type' => 'array', 'items' => $obj([
            'key' => ['type' => 'string', 'enum' => array_keys($keys)], 'score' => $num, 'rationale' => $str,
        ])];

        return $obj([
            'company' => $obj(['name' => $str, 'sector' => $str, 'industry' => $str, 'business_summary' => $str]),
            'sections' => ['type' => 'array', 'items' => $obj([
                'key' => $str, 'title' => $str, 'paragraphs' => $strs, 'bullets' => $strs,
                'tables' => ['type' => 'array', 'items' => $obj([
                    'caption' => $str, 'headers' => $strs, 'rows' => ['type' => 'array', 'items' => $strs],
                ])],
            ])],
            'financial_scores' => $scores(self::FINANCIAL),
            'technical_scores' => $scores(self::TECHNICAL),
            'risks' => ['type' => 'array', 'items' => $obj(['area' => $str, 'level' => ['type' => 'string', 'enum' => ['Low', 'Moderate', 'High']], 'note' => $str])],
            'valuation' => $obj([
                'bear_fair_value' => ['type' => ['number', 'null']], 'base_fair_value' => ['type' => ['number', 'null']], 'bull_fair_value' => ['type' => ['number', 'null']],
                'status' => $str, 'note' => $str,
            ]),
            'scorecard' => $obj([
                'data_confidence' => ['type' => 'string', 'enum' => ['High', 'Medium', 'Low']],
                'business_quality' => $str, 'financial_risk' => $str, 'valuation_status' => $str, 'technical_trend' => $str,
                'fair_value' => $str, 'accumulation_zone' => $str, 'breakout_entry' => $str, 'invalidation' => $str, 'horizon' => $str,
                'positives' => $strs, 'concerns' => $strs, 'monitor' => $strs,
                'assessment' => ['type' => 'string', 'enum' => self::ASSESSMENTS],
            ]),
            'unverified' => $strs,
            'sources' => ['type' => 'array', 'items' => $obj(['title' => $str, 'url' => $str])],
        ]);
    }

    // ─── OpenAI (Responses API, with web search) ─────────────────────────────

    private function callOpenAi(string $system, string $user, array $schema): array
    {
        $key = config('services.openai.api_key');
        $payload = [
            'model' => config('services.openai.model'),
            'instructions' => $system,
            'input' => $user,
            'tools' => [['type' => 'web_search']],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'company_review', 'strict' => true, 'schema' => $schema]],
            'max_output_tokens' => 40000,
        ];
        if ($effort = config('services.openai.reasoning_effort')) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        try {
            $response = Http::withToken($key)->timeout(900)->acceptJson()->post('https://api.openai.com/v1/responses', $payload);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Could not reach OpenAI: ' . $e->getMessage());
        }

        if (!$response->successful()) {
            $status = $response->status();
            $detail = (string) ($response->json('error.message') ?? '');
            $code   = (string) ($response->json('error.code') ?? '');
            throw new \RuntimeException(match (true) {
                $status === 401 => 'OpenAI rejected the API key — check OPENAI_API_KEY',
                $code === 'insufficient_quota' => 'OpenAI says the account is out of credit or over its quota — check billing',
                $status === 429 => 'OpenAI rate limit reached — wait a minute and try again',
                $status === 404 => 'OpenAI does not know the model "' . $payload['model'] . '" for this key — set OPENAI_MODEL to one you can use',
                $status >= 500  => 'OpenAI is having trouble right now — try again shortly',
                default         => 'OpenAI request failed (' . $status . ')' . ($detail !== '' ? ': ' . $detail : ''),
            });
        }

        if ($response->json('status') === 'incomplete') {
            throw new \RuntimeException('OpenAI ran out of room before finishing the report — try again');
        }

        $text = '';
        foreach ((array) $response->json('output', []) as $item) {
            if (($item['type'] ?? '') !== 'message') continue;
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? '') === 'refusal') throw new \RuntimeException('OpenAI declined to answer this request');
                if (($part['type'] ?? '') === 'output_text') $text .= $part['text'] ?? '';
            }
        }

        return [
            'text' => $text,
            'input_tokens' => (int) $response->json('usage.input_tokens', 0),
            'output_tokens' => (int) $response->json('usage.output_tokens', 0),
            'model' => (string) ($response->json('model') ?? $payload['model']),
        ];
    }
}
