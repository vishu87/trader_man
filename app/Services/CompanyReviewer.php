<?php

namespace App\Services;

use App\Models\Company;
use App\Services\Trading\SignalContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * AI research on ONE company, in two separate reviews that are tracked separately:
 *
 *   FINANCIAL (manual, web research, ~$0.3-0.5): business, financials, balance sheet, governance, valuation -> a financial rating out of 10.
 *   TECHNICAL (weekly for tracked companies, own data only, a few cents): our chart data, ChartInk signals and Fib levels -> a technical rating.
 *
 * The model gives per-parameter scores; the ratings are NOT taken from it but worked out here with fixed weights, so the numbers are
 * consistent from one review to the next. Overall = 0.70 x the latest financial + 0.30 x the latest technical.
 *
 *   Financial = business quality 15, growth 15, profitability / returns 15, balance sheet 15, cash flow / earnings quality 15,
 *               management / governance 10, future growth 10, valuation 5
 *   Technical = long-term trend 25, moving-average alignment 20, momentum 15, volume / accumulation 15, relative strength 15,
 *               support / resistance / risk-reward 10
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
    /** USD per 1M tokens: [input, cached input, output]. Longest matching model-name prefix wins. Used only for the cost estimate shown. */
    const PRICES = [
        'gpt-5.4-mini' => [0.75, 0.075, 4.5], 'gpt-5.4-nano' => [0.2, 0.02, 1.25], 'gpt-5.4' => [2.5, 0.25, 15.0],
    ];
    const SEARCH_CALL_USD = 0.01;   // web search tool: $10 per 1,000 calls

    const ASSESSMENTS = ['Attractive', 'Gradual Accumulation', 'Watchlist', 'Avoid'];

    /** @var callable|null fn(string $system, string $user, array $schema): array{text: string, input_tokens: int, output_tokens: int, model: string} */
    private $llm;

    public function __construct(?callable $llm = null)
    {
        $this->llm = $llm;
    }

    /** Estimated USD for one call; null when the model's price is not known. */
    public static function cost(string $model, int $in, int $cached, int $out, int $searches = 0): ?float
    {
        $best = null;
        foreach (self::PRICES as $prefix => $p) {
            if (str_starts_with($model, $prefix) && ($best === null || strlen($prefix) > strlen($best))) $best = $prefix;
        }
        if ($best === null) return null;
        [$pi, $pc, $po] = self::PRICES[$best];
        $cached = min($cached, $in);
        return round((($in - $cached) * $pi + $cached * $pc + $out * $po) / 1e6 + $searches * self::SEARCH_CALL_USD, 4);
    }

    public static function fullModel(): string { return (string) (config('services.openai.review_model') ?: config('services.openai.model')); }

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
    public function review(Company $company, string $source = 'manual', string $mode = 'financial'): array
    {
        $mode = $mode === 'technical' ? 'technical' : 'financial';   // ('full' from older callers = financial)

        if ($this->llm === null && !self::keySet()) {
            throw new \RuntimeException('OPENAI_API_KEY is not set. Add it to .env (and save the file); if the config is cached run `php artisan config:clear`.');
        }

        $cap = (int) config($mode === 'technical' ? 'services.ai.max_tech_reviews_per_day' : 'services.ai.max_reviews_per_day');
        if ($cap > 0 && DB::table('company_reviews')->where('created_at', '>=', today())->where('kind', $mode === 'technical' ? '=' : '!=', 'technical')->count() >= $cap) {
            $name = $mode === 'technical' ? 'AI_MAX_TECH_REVIEWS_PER_DAY' : 'AI_MAX_REVIEWS_PER_DAY';
            throw new \RuntimeException("Daily limit of {$cap} " . ($mode === 'technical' ? 'technical' : 'financial') . " reviews reached ({$name}) — it resets tomorrow");
        }

        $call = $this->llm ?? [$this, 'callOpenAi'];

        if ($mode === 'technical') {
            $answer = $call(self::technicalSystemPrompt(), $this->technicalUserPrompt($company), self::technicalSchema(), 'technical');
            return $this->storeTechnical($company, self::parseTechnical((string) $answer['text']), $answer, $source);
        }

        $answer = $call(self::systemPrompt(), $this->userPrompt($company), self::schema(), 'financial');

        return $this->store($company, self::parse((string) $answer['text']), $answer, $source);
    }

    // ─── Technical review: our own data only, no web search, a small model ──

    public static function technicalSchema(): array
    {
        $str = ['type' => 'string']; $strs = ['type' => 'array', 'items' => $str];
        $obj = fn (array $props) => ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props];
        return $obj([
            'technical_scores' => ['type' => 'array', 'items' => $obj(['key' => ['type' => 'string', 'enum' => array_keys(self::TECHNICAL)], 'score' => ['type' => 'number'], 'rationale' => $str])],
            'summary' => $strs, 'bullets' => $strs,
            'technical_trend' => $str, 'accumulation_zone' => $str, 'breakout_entry' => $str, 'invalidation' => $str,
        ]);
    }

    public static function technicalSystemPrompt(): string
    {
        $tw = implode(', ', array_map(fn ($k) => self::TECHNICAL[$k][0] . ' ' . self::TECHNICAL[$k][1] . '%', array_keys(self::TECHNICAL)));
        return <<<PROMPT
You are a disciplined technical analyst for Indian equities (long-only, delivery). You are given pre-computed market data for ONE stock: candle tables with moving averages, indicators, ChartInk signals and Fibonacci levels. Use only what is given (you may derive RSI, MACD, ADX, OBV from the candles and say they are derived; if you can browse, you may check the index trend for relative strength).

Score each technical parameter 0-10 (one decimal) with a one-sentence rationale: {$tw}. The rating is computed from your scores by fixed weights, so score each on its own. Relative strength: judge from the stock's own trend / returns if no index data is given, and say so.
Also give: a short summary (2-4 sentences in "summary"), key bullets, the technical trend (one line), an accumulation zone, a breakout entry and an invalidation level as price levels in ₹ (text, e.g. "₹1,180 - 1,240"; "n/a" if unsupported).
Never invent data. Plain text only inside strings.
PROMPT;
    }

    private function technicalUserPrompt(Company $c): string
    {
        return "Company: {$c->name}\nListing: {$c->exchange}:{$c->symbol}\nToday: " . today()->toDateString()
            . ($c->financial_rating !== null ? "\nFinancial rating from our last financial review: {$c->financial_rating} (context only — do not rate fundamentals)" : '')
            . "\n\n=== OUR DATA (computed by code from stored candles — treat as accurate) ===\n" . $this->technicalPack($c)
            . "\n\n=== TASK ===\nGive the technical review of this stock from this data, as JSON.";
    }

    /** Read + clean a technical answer (also used for answers pasted from a chat window). */
    public static function parseTechnical(string $text): array
    {
        $t = self::extractJson($text);
        if (!isset($t['technical_scores']) || !is_array($t['technical_scores'])) {
            throw new \RuntimeException('The JSON has no technical_scores — it is not in the requested format.');
        }
        $str = fn ($v) => is_scalar($v) ? self::cleanText((string) $v) : '';
        $list = fn ($v) => is_array($v) ? array_values(array_map($str, array_filter($v, 'is_scalar'))) : [];
        $out = [
            'technical_scores' => array_values(array_map(fn ($r) => ['key' => $str($r['key'] ?? ''), 'score' => $r['score'] ?? null, 'rationale' => $str($r['rationale'] ?? '')], array_filter($t['technical_scores'], 'is_array'))),
            'summary' => $list($t['summary'] ?? []), 'bullets' => $list($t['bullets'] ?? []),
        ];
        foreach (['technical_trend', 'accumulation_zone', 'breakout_entry', 'invalidation'] as $k) $out[$k] = $str($t[$k] ?? '');
        return $out;
    }

    private function storeTechnical(Company $company, array $t, array $answer, string $source): array
    {
        $tech = self::weighted(self::scoreMap($t['technical_scores']), self::TECHNICAL);
        if ($tech === null) throw new \RuntimeException('The answer had no usable technical scores (each needs a key from the list and a number 0-10)');

        $fin     = $company->financial_rating !== null ? (float) $company->financial_rating : null;
        $overall = self::overall($fin, $tech);
        $report  = [
            'kind' => 'technical',
            'company' => ['name' => (string) $company->name, 'sector' => (string) $company->sector, 'industry' => (string) $company->industry, 'business_summary' => ''],
            'technical_scores' => $t['technical_scores'],
            'summary' => $t['summary'], 'bullets' => $t['bullets'],
            'scorecard' => ['technical_trend' => $t['technical_trend'], 'accumulation_zone' => $t['accumulation_zone'], 'breakout_entry' => $t['breakout_entry'], 'invalidation' => $t['invalidation']],
            '_ratings' => ['technical' => $tech],
        ];
        $now = now();

        return DB::transaction(function () use ($company, $report, $tech, $overall, $answer, $source, $now) {
            $id = DB::table('company_reviews')->insertGetId([
                'com_id' => $company->id, 'kind' => 'technical', 'financial_rating' => null, 'technical_rating' => $tech, 'overall_rating' => $overall,
                'verdict' => null, 'data_confidence' => null,
                'report' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'model' => mb_substr((string) ($answer['model'] ?? ''), 0, 60), 'input_tokens' => (int) ($answer['input_tokens'] ?? 0), 'output_tokens' => (int) ($answer['output_tokens'] ?? 0),
                'search_calls' => 0, 'cost_usd' => $answer['cost_usd'] ?? null, 'source' => $source, 'created_at' => $now,
            ]);
            DB::table('companies')->where('id', $company->id)->update(['technical_rating' => $tech, 'overall_rating' => $overall, 'ai_tech_reviewed_at' => $now, 'ai_reviewed_at' => $now]);
            Company::flushCache();
            return ['id' => $id, 'kind' => 'technical', 'financial_rating' => $company->financial_rating, 'technical_rating' => $tech, 'overall_rating' => $overall, 'verdict' => $company->ai_verdict, 'cost_usd' => $answer['cost_usd'] ?? null];
        });
    }

    // ─── Manual route: the prompt goes to ChatGPT / Claude in a browser, the answer is pasted back ───

    const MANUAL_SOURCES = ['chatgpt' => 'ChatGPT', 'claude' => 'Claude', 'other' => 'Other AI'];

    /** The whole prompt for a chat window: instructions, our data, and the exact JSON the answer must be. $kind = financial | technical */
    public function manualPrompt(Company $company, string $kind = 'financial'): string
    {
        $tech = $kind === 'technical';
        return ($tech ? self::technicalSystemPrompt() : self::systemPrompt())
            . "\n\n" . ($tech ? $this->technicalUserPrompt($company) : $this->userPrompt($company))
            . "\n\n=== ANSWER FORMAT ===\n" . ($tech ? 'Use only the data above.' : 'Use your web search / research tool for the fundamentals.')
            . " Then reply with ONE JSON object and nothing else: no introduction, no closing remarks, no markdown outside the JSON. Put it in a single ```json code block. It must follow this JSON Schema exactly (every field required; use \"unverified\" or \"n/a\" text, or null where numbers are allowed, instead of leaving anything out):\n"
            . json_encode($tech ? self::technicalSchema() : self::schema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Store an answer pasted from a chat window. Throws \RuntimeException with a message fit to show. */
    public function import(Company $company, string $text, string $source, string $kind = 'financial'): array
    {
        $label  = self::MANUAL_SOURCES[$source] ?? self::MANUAL_SOURCES['other'];
        $answer = ['text' => $text, 'model' => "{$label} (pasted)", 'input_tokens' => 0, 'output_tokens' => 0];

        return $kind === 'technical'
            ? $this->storeTechnical($company, self::parseTechnical($text), $answer, 'manual')
            : $this->store($company, self::parse($text), $answer, 'manual');
    }

    /** Web-search answers carry citations like "([site.com](https://site.com/x?utm_source=openai))" inside the text: keep the readable part only. */
    public static function cleanText(string $v): string
    {
        $v = preg_replace('/\[([^\]]+)\]\((?:https?:\/\/)[^)\s]*\)/u', '$1', $v);
        $v = preg_replace('/\s*\(\s*\)/u', '', (string) $v);
        return trim((string) $v);
    }

    /** The JSON object in an answer (code fences, a sentence before / after are fine). */
    public static function extractJson(string $text): array
    {
        $text = trim($text);
        $data = json_decode($text, true);
        if (!is_array($data)) {
            $from = strpos($text, '{');
            $to   = strrpos($text, '}');
            $data = ($from !== false && $to > $from) ? json_decode(substr($text, $from, $to - $from + 1), true) : null;
        }
        if (!is_array($data)) {
            throw new \RuntimeException('Could not read that as JSON — it may be cut off. Ask the AI to "continue" or answer again in the exact JSON format, then paste the whole JSON.');
        }
        return $data;
    }

    /** Pull the JSON object out of an answer (code fences, a sentence before / after) and make it safe for the report page. */
    public static function parse(string $text): array
    {
        $data = self::extractJson($text);
        if (!isset($data['financial_scores']) || !is_array($data['financial_scores'])) {
            throw new \RuntimeException('The JSON has no financial_scores — it is not in the requested format.');
        }

        // fill what the report page reads, so a missing field never breaks it
        $str = fn ($v) => is_scalar($v) ? self::cleanText((string) $v) : '';
        $list = fn ($v) => is_array($v) ? array_values(array_map($str, array_filter($v, 'is_scalar'))) : [];
        $data['company'] = ['name' => $str($data['company']['name'] ?? ''), 'sector' => $str($data['company']['sector'] ?? ''), 'industry' => $str($data['company']['industry'] ?? ''), 'business_summary' => $str($data['company']['business_summary'] ?? '')];
        $data['sections'] = array_values(array_map(fn ($sec) => [
            'key' => $str($sec['key'] ?? ''), 'title' => $str($sec['title'] ?? ''), 'paragraphs' => $list($sec['paragraphs'] ?? []), 'bullets' => $list($sec['bullets'] ?? []),
            'tables' => array_values(array_map(fn ($t) => [
                'caption' => $str($t['caption'] ?? ''), 'headers' => $list($t['headers'] ?? []),
                'rows' => array_values(array_map($list, array_filter((array) ($t['rows'] ?? []), 'is_array'))),
            ], array_filter((array) ($sec['tables'] ?? []), 'is_array'))),
        ], array_filter((array) ($data['sections'] ?? []), 'is_array')));
        $data['financial_scores'] = array_values(array_map(fn ($r) => ['key' => $str($r['key'] ?? ''), 'score' => $r['score'] ?? null, 'rationale' => $str($r['rationale'] ?? '')], array_filter($data['financial_scores'], 'is_array')));
        unset($data['technical_scores']);
        $data['risks'] = array_values(array_map(fn ($r) => ['area' => $str($r['area'] ?? ''), 'level' => in_array($r['level'] ?? '', ['Low', 'Moderate', 'High'], true) ? $r['level'] : 'Moderate', 'note' => $str($r['note'] ?? '')], array_filter((array) ($data['risks'] ?? []), 'is_array')));
        $v = (array) ($data['valuation'] ?? []);
        $num = fn ($x) => is_numeric($x) ? (float) $x : null;
        $data['valuation'] = ['bear_fair_value' => $num($v['bear_fair_value'] ?? null), 'base_fair_value' => $num($v['base_fair_value'] ?? null), 'bull_fair_value' => $num($v['bull_fair_value'] ?? null), 'status' => $str($v['status'] ?? ''), 'note' => $str($v['note'] ?? '')];
        $sc = (array) ($data['scorecard'] ?? []);
        $card = [];
        foreach (['data_confidence', 'business_quality', 'financial_risk', 'valuation_status', 'fair_value', 'horizon', 'assessment'] as $k) $card[$k] = $str($sc[$k] ?? '');
        foreach (['positives', 'concerns', 'monitor'] as $k) $card[$k] = $list($sc[$k] ?? []);
        $data['scorecard'] = $card;
        $data['unverified'] = $list($data['unverified'] ?? []);
        $data['sources'] = array_values(array_map(fn ($x) => ['title' => $str($x['title'] ?? ''), 'url' => $str($x['url'] ?? '')], array_filter((array) ($data['sources'] ?? []), 'is_array')));

        return $data;
    }

    /** Score, store the report and update the company. */
    /** Store a FINANCIAL review. The overall rating combines it with the company's latest technical rating (if any). */
    private function store(Company $company, array $data, array $answer, string $source): array
    {
        $fin = self::weighted(self::scoreMap($data['financial_scores']), self::FINANCIAL);
        if ($fin === null) {
            throw new \RuntimeException('The answer had no usable scores (each score needs a key from the list and a number 0-10)');
        }
        $tech    = $company->technical_rating !== null ? (float) $company->technical_rating : null;
        $overall = self::overall($fin, $tech);

        $assessment = (string) ($data['scorecard']['assessment'] ?? '');
        $verdict    = in_array($assessment, self::ASSESSMENTS, true) ? $assessment : null;
        $confidence = in_array($data['scorecard']['data_confidence'] ?? '', ['High', 'Medium', 'Low'], true) ? $data['scorecard']['data_confidence'] : null;

        $data['kind'] = 'financial';
        $data['_ratings'] = ['financial' => $fin];
        $now = now();

        return DB::transaction(function () use ($company, $data, $fin, $tech, $overall, $verdict, $confidence, $answer, $source, $now) {
            $id = DB::table('company_reviews')->insertGetId([
                'com_id' => $company->id, 'kind' => 'financial', 'financial_rating' => $fin, 'technical_rating' => null, 'overall_rating' => $overall,
                'verdict' => $verdict, 'data_confidence' => $confidence,
                'report' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'model' => mb_substr((string) ($answer['model'] ?? ''), 0, 60), 'input_tokens' => (int) ($answer['input_tokens'] ?? 0), 'output_tokens' => (int) ($answer['output_tokens'] ?? 0),
                'search_calls' => (int) ($answer['search_calls'] ?? 0), 'cost_usd' => $answer['cost_usd'] ?? null,
                'source' => $source, 'created_at' => $now,
            ]);

            $update = ['financial_rating' => $fin, 'overall_rating' => $overall, 'ai_verdict' => $verdict, 'ai_reviewed_at' => $now, 'ai_financial_reviewed_at' => $now];
            $co = $data['company'] ?? [];
            if (!empty($co['name']) && !$company->name)  $update['name'] = mb_substr(trim($co['name']), 0, 150);
            if (!empty($co['sector']))   $update['sector']   = mb_substr(trim($co['sector']), 0, 120);
            if (!empty($co['industry'])) $update['industry'] = mb_substr(trim($co['industry']), 0, 120);
            DB::table('companies')->where('id', $company->id)->update($update);
            Company::flushCache();

            return ['id' => $id, 'kind' => 'financial', 'financial_rating' => $fin, 'technical_rating' => $tech, 'overall_rating' => $overall, 'verdict' => $verdict, 'data_confidence' => $confidence, 'cost_usd' => $answer['cost_usd'] ?? null];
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
        return "Company: {$c->name}" . ($c->name ? '' : '(name unknown — find it)') . "\nListing: {$c->exchange}:{$c->symbol}" . ($c->isin ? "\nISIN: {$c->isin}" : '')
            . ($c->sector ? "\nSector (ours): {$c->sector}" : '') . "\nToday: " . today()->toDateString()
            . "\n\n=== TASK ===\nResearch the fundamentals on the web (company filings / investor relations, NSE / BSE, Screener.in and similar), then produce the financial research report and the scores as JSON, following the system instructions. Do not do technical / chart analysis — that is a separate review.";
    }

    public static function systemPrompt(): string
    {
        $fw = implode(', ', array_map(fn ($k) => self::FINANCIAL[$k][0] . ' ' . self::FINANCIAL[$k][1] . '%', array_keys(self::FINANCIAL)));
        return <<<PROMPT
You are a senior Indian equity research analyst. Produce an institutional-quality research report on ONE listed Indian company for a long-only delivery investor.

Use web search for the fundamentals (annual reports, quarterly results, shareholding pattern, concalls, peers). This is the FINANCIAL review only: do not include chart / technical analysis (it is done separately from our own market data).

Report sections, in this order, each as one entry of "sections" (key = short id): company overview; market snapshot; financial performance (5 years + TTM: revenue, EBITDA, EBITDA margin, PAT, EPS, ROE, ROCE, with 3 / 5-year CAGRs); latest quarter (YoY and QoQ); balance sheet and cash flow (debt, D/E, interest cover, working capital, CFO, capex, FCF); shareholding and governance (promoter holding and pledge, FII / DII trend, auditor, related-party concerns); peer comparison; growth drivers; risks (each low / moderate / high); valuation (P/E, P/B, EV/EBITDA, vs peers and its own history, bear / base / bull fair value); financial rating; final verdict. Use tables (headers + rows of text) for numbers and bullets for lists. Be specific with numbers and years.

Scoring (0-10, one decimal, per parameter, with a one-sentence rationale). You give the parameter scores; the ratings are computed from them by fixed weights, so score each parameter honestly on its own.
- Financial parameters (weights): {$fw}.
Bands: 9-10 Exceptional, 8-8.9 Very strong, 7-7.9 Good, 6-6.9 Moderate, 5-5.9 Weak, below 5 High risk. (The overall rating, 0.70 financial + 0.30 technical, is worked out by the system.)

Rules:
- Never fabricate. Anything you could not verify must be written as "unverified" and listed in "unverified". Set data_confidence High / Medium / Low accordingly, and score down parameters you could not verify.
- The scorecard's fair_value is a price level in ₹ (text, e.g. "₹1,180 – 1,240"); say "n/a" when you cannot support one. "assessment" (your view on the business and valuation) is exactly one of: Attractive, Gradual Accumulation, Watchlist, Avoid. horizon is the holding period that fits (e.g. "12-24 months").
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
            'risks' => ['type' => 'array', 'items' => $obj(['area' => $str, 'level' => ['type' => 'string', 'enum' => ['Low', 'Moderate', 'High']], 'note' => $str])],
            'valuation' => $obj([
                'bear_fair_value' => ['type' => ['number', 'null']], 'base_fair_value' => ['type' => ['number', 'null']], 'bull_fair_value' => ['type' => ['number', 'null']],
                'status' => $str, 'note' => $str,
            ]),
            'scorecard' => $obj([
                'data_confidence' => ['type' => 'string', 'enum' => ['High', 'Medium', 'Low']],
                'business_quality' => $str, 'financial_risk' => $str, 'valuation_status' => $str,
                'fair_value' => $str, 'horizon' => $str,
                'positives' => $strs, 'concerns' => $strs, 'monitor' => $strs,
                'assessment' => ['type' => 'string', 'enum' => self::ASSESSMENTS],
            ]),
            'unverified' => $strs,
            'sources' => ['type' => 'array', 'items' => $obj(['title' => $str, 'url' => $str])],
        ]);
    }

    // ─── OpenAI (Responses API, with web search) ─────────────────────────────

    /** @param string $kind 'financial' (web research) | 'technical' (our data only, no tools) */
    private function callOpenAi(string $system, string $user, array $schema, string $kind = 'financial'): array
    {
        $key  = config('services.openai.api_key');
        $full = $kind !== 'technical';
        $model  = $full ? self::fullModel() : (string) config('services.openai.tech_model');
        $effort = $full ? config('services.openai.review_effort') : config('services.openai.tech_effort');

        $payload = [
            'model' => $model,
            'instructions' => $system,
            'input' => $user,
            'text' => ['format' => ['type' => 'json_schema', 'name' => $full ? 'company_review' : 'technical_refresh', 'strict' => true, 'schema' => $schema]],
            'max_output_tokens' => $full ? 40000 : 12000,
        ];
        if ($full) {
            $payload['tools'] = [['type' => 'web_search', 'search_context_size' => (string) (config('services.openai.review_search_context') ?: 'low')]];
            if ($cap = (int) config('services.openai.review_max_searches')) $payload['max_tool_calls'] = $cap;
        }
        // only reasoning models accept this (gpt-5.x, o-series); an empty setting leaves it out
        if ($effort && preg_match('/^(gpt-5|o\d)/', $model)) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        try {
            $response = Http::withToken($key)->timeout($full ? 900 : 300)->acceptJson()->post('https://api.openai.com/v1/responses', $payload);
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
                $status === 404 => 'OpenAI does not know the model "' . $payload['model'] . '" for this key — set ' . ($full ? 'OPENAI_REVIEW_MODEL / OPENAI_MODEL' : 'OPENAI_TECH_MODEL') . ' to one you can use',
                $status >= 500  => 'OpenAI is having trouble right now — try again shortly',
                default         => 'OpenAI request failed (' . $status . ')' . ($detail !== '' ? ': ' . $detail : ''),
            });
        }

        if ($response->json('status') === 'incomplete') {
            throw new \RuntimeException('OpenAI ran out of room before finishing' . ($full ? ' the report' : '') . ' — try again');
        }

        $text = ''; $searches = 0;
        foreach ((array) $response->json('output', []) as $item) {
            if (($item['type'] ?? '') === 'web_search_call') $searches++;
            if (($item['type'] ?? '') !== 'message') continue;
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? '') === 'refusal') throw new \RuntimeException('OpenAI declined to answer this request');
                if (($part['type'] ?? '') === 'output_text') $text .= $part['text'] ?? '';
            }
        }

        $in = (int) $response->json('usage.input_tokens', 0);
        $out = (int) $response->json('usage.output_tokens', 0);
        $used = (string) ($response->json('model') ?? $payload['model']);

        return [
            'text' => $text, 'input_tokens' => $in, 'output_tokens' => $out, 'model' => $used, 'search_calls' => $searches,
            'cost_usd' => self::cost($used, $in, (int) $response->json('usage.input_tokens_details.cached_tokens', 0), $out, $searches),
        ];
    }
}
