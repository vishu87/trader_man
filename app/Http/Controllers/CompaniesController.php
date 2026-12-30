<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyEditor;
use App\Services\CompanyReviewer;
use App\Services\Scanner\HistoryFetcher;
use Illuminate\Support\Facades\Cache;
use App\Console\Commands\ReviewCompanies;

/**
 * The central list of companies (one row per exchange listing). Zerodha symbol, instrument token, name, ISIN and listing date are kept
 * only here; watchlists, portfolio, trades, candles … point at a company with com_id.
 */
class CompaniesController extends Controller
{
    const PER_PAGE = 50;

    public function index()
    {
        return Inertia::render('Companies/Index')->withViewData(['sidebar' => 'companies']);
    }

    private static function row($c): array
    {
        return [
            'id' => $c->id, 'exchange' => $c->exchange, 'symbol' => $c->symbol, 'zerodha_symbol' => $c->zerodha_symbol, 'name' => $c->name, 'isin' => $c->isin,
            'sector' => $c->sector, 'industry' => $c->industry,
            'financial_rating' => $c->financial_rating !== null ? (float) $c->financial_rating : null, 'technical_rating' => $c->technical_rating !== null ? (float) $c->technical_rating : null,
            'overall_rating' => $c->overall_rating !== null ? (float) $c->overall_rating : null, 'ai_verdict' => $c->ai_verdict, 'ai_reviewed_at' => $c->ai_reviewed_at ? substr((string) $c->ai_reviewed_at, 0, 16) : null,
            'ai_full_reviewed_at' => $c->ai_full_reviewed_at ? substr((string) $c->ai_full_reviewed_at, 0, 16) : null,
            'listing_date' => $c->listing_date ? substr((string) $c->listing_date, 0, 10) : null,
            'instrument_token' => $c->instrument_token ? (int) $c->instrument_token : null,
            'yellow_weekly' => (int) $c->yellow_weekly, 'yellow_monthly' => (int) $c->yellow_monthly,
            'watchlists' => (int) ($c->watchlists ?? 0), 'holdings' => (int) ($c->holdings ?? 0), 'trades' => (int) ($c->trades ?? 0), 'has_candles' => (bool) ($c->has_candles ?? false),
        ];
    }

    // ─── API: the list ───────────────────────────────────────────────────────

    public function list(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), [
            'search' => 'nullable|string|max:80', 'exchange' => 'nullable|in:NSE,BSE', 'missing' => 'nullable|in:name,token,isin,listing_date',
            'page' => 'nullable|integer|min:1', 'sort' => 'nullable|in:symbol,name,listing_date,id,overall_rating,ai_reviewed_at,sector', 'dir' => 'nullable|in:asc,desc',
        ]);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $q = DB::table('companies as c');
        if ($s = trim((string) $request->search)) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $s) . '%';
            $q->where(fn ($w) => $w->where('c.symbol', 'like', $like)->orWhere('c.zerodha_symbol', 'like', $like)->orWhere('c.name', 'like', $like)->orWhere('c.isin', 'like', $like));
        }
        if ($request->filled('exchange')) $q->where('c.exchange', $request->exchange);
        if ($m = $request->missing) {
            $col = ['name' => 'name', 'token' => 'instrument_token', 'isin' => 'isin', 'listing_date' => 'listing_date'][$m];
            $q->whereNull("c.$col");
        }

        $total = (clone $q)->count();
        $sort  = $request->input('sort', 'symbol');
        $dir   = $request->input('dir') === 'desc' ? 'desc' : 'asc';
        $page  = max(1, (int) $request->input('page', 1));

        $rows = $q->select('c.*')
            ->selectSub(DB::table('watchlist_items')->selectRaw('COUNT(*)')->whereColumn('com_id', 'c.id'), 'watchlists')
            ->selectSub(DB::table('portfolio_holdings')->selectRaw('COUNT(*)')->whereColumn('com_id', 'c.id'), 'holdings')
            ->selectSub(DB::table('trades')->selectRaw('COUNT(*)')->whereColumn('com_id', 'c.id'), 'trades')
            ->selectSub(DB::table('stock_candle_sync')->selectRaw('COUNT(*)')->whereColumn('com_id', 'c.id'), 'has_candles')
            ->orderBy("c.$sort", $dir)->orderBy('c.id')
            ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get()->map(fn ($c) => self::row($c))->values();

        return Response::json([
            'success' => true, 'companies' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'per_page' => self::PER_PAGE,
            'summary' => [
                'all' => Company::count(), 'nse' => Company::where('exchange', 'NSE')->count(), 'bse' => Company::where('exchange', 'BSE')->count(),
                'no_name' => Company::whereNull('name')->count(), 'no_token' => Company::whereNull('instrument_token')->count(),
            ],
        ], 200);
    }

    // ─── API: the typing dropdown (Watchlist / Portfolio / Trades add forms) ─

    public function search(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $s = trim((string) $request->input('q'));
        if ($s === '') return Response::json(['success' => true, 'companies' => []], 200);

        $esc = str_replace(['%', '_'], ['\\%', '\\_'], $s);
        $rows = Company::query()
            ->where(fn ($w) => $w->where('symbol', 'like', "$esc%")->orWhere('zerodha_symbol', 'like', "$esc%")->orWhere('name', 'like', "%$esc%")->orWhere('isin', 'like', "$esc%"))
            ->when($request->filled('exchange'), fn ($w) => $w->where('exchange', $request->exchange))
            // exact symbol first, then symbols that start with it, then name matches
            ->orderByRaw('(symbol = ?) DESC, (symbol LIKE ?) DESC, symbol', [$s, "$esc%"])
            ->limit(10)->get()
            ->map(fn ($c) => ['id' => $c->id, 'symbol' => $c->symbol, 'exchange' => $c->exchange, 'zerodha_symbol' => $c->zerodha_symbol, 'name' => $c->name])->values();

        return Response::json(['success' => true, 'companies' => $rows], 200);
    }

    // ─── API: add / edit ─────────────────────────────────────────────────────

    public function save(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer', 'symbol' => 'required|string|max:50', 'exchange' => 'required|in:NSE,BSE',
            'zerodha_symbol' => 'nullable|string|max:50', 'name' => 'nullable|string|max:150', 'sector' => 'nullable|string|max:120', 'industry' => 'nullable|string|max:120', 'isin' => 'nullable|string|max:20', 'listing_date' => 'nullable|date_format:Y-m-d',
        ]);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        if ($request->filled('id')) {
            $c = Company::find($request->id);
            if (!$c) return $this->fail('That company no longer exists');
        } else {
            $symbol = Company::clean($request->symbol);
            if (!preg_match(CompanyEditor::SYMBOL_PATTERN, $symbol)) return $this->fail('Symbol can only contain letters, numbers and & - . _ (and spaces)');
            if (Company::where('exchange', $request->exchange)->where('symbol', $symbol)->exists()) return $this->fail("{$request->exchange}:{$symbol} is already a company");
            $c = Company::create(['exchange' => $request->exchange, 'symbol' => $symbol, 'zerodha_symbol' => $symbol]);
        }

        $err = CompanyEditor::update($c, $request->only(['symbol', 'exchange', 'zerodha_symbol', 'name', 'sector', 'industry', 'isin', 'listing_date']));
        if ($err) {
            if (!$request->filled('id')) $c->delete();   // a new company that failed validation is not kept half-made
            return $this->fail($err);
        }

        return Response::json(['success' => true, 'message' => $request->filled('id') ? 'Company updated' : 'Company added', 'company' => self::row($c->fresh())], 200);
    }

    // ─── API: company details popup + AI review ─────────────────────────────

    /** The company by id, or by symbol (+ exchange, NSE default). */
    private function find(Request $request): ?Company
    {
        if ($request->filled('com_id')) return Company::find((int) $request->com_id);
        if ($request->filled('symbol')) return Company::lookup((string) $request->symbol, $request->input('exchange') ?: 'NSE');
        return null;
    }

    private static function reviewSummary($r): array
    {
        $rep = json_decode((string) $r->report, true) ?: [];
        $sc  = $rep['scorecard'] ?? [];
        return [
            'id' => $r->id, 'created_at' => substr((string) $r->created_at, 0, 16), 'model' => $r->model, 'source' => $r->source, 'kind' => $r->kind,
            'cost_usd' => $r->cost_usd !== null ? (float) $r->cost_usd : null, 'search_calls' => (int) $r->search_calls,
            'financial_rating' => $r->financial_rating !== null ? (float) $r->financial_rating : null, 'technical_rating' => $r->technical_rating !== null ? (float) $r->technical_rating : null,
            'overall_rating' => $r->overall_rating !== null ? (float) $r->overall_rating : null, 'band' => CompanyReviewer::band($r->overall_rating !== null ? (float) $r->overall_rating : null),
            'verdict' => $r->verdict, 'data_confidence' => $r->data_confidence,
            'scorecard' => $sc, 'summary' => $rep['company']['business_summary'] ?? null,
            'financial_scores' => $rep['financial_scores'] ?? [], 'technical_scores' => $rep['technical_scores'] ?? [],
        ];
    }

    public function detail(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $c = $this->find($request);
        if (!$c) return $this->fail('That company is not in the list');

        $buckets = DB::table('trades as t')->join('trade_buckets as b', 'b.id', '=', 't.bucket_id')->where('t.com_id', $c->id)->pluck('b.name')->all();
        $latest  = DB::table('company_reviews')->where('com_id', $c->id)->orderByDesc('id')->first();
        $history = DB::table('company_reviews')->where('com_id', $c->id)->orderByDesc('id')->limit(10)
            ->get(['id', 'created_at', 'financial_rating', 'technical_rating', 'overall_rating', 'verdict', 'model', 'kind', 'cost_usd'])
            ->map(fn ($h) => ['id' => $h->id, 'created_at' => substr((string) $h->created_at, 0, 16), 'financial_rating' => $h->financial_rating, 'technical_rating' => $h->technical_rating, 'overall_rating' => $h->overall_rating, 'verdict' => $h->verdict, 'model' => $h->model, 'kind' => $h->kind, 'cost_usd' => $h->cost_usd !== null ? (float) $h->cost_usd : null])->values();

        $state = Cache::get(ReviewCompanies::statusKey($c->id));
        if ($state && ($state['state'] ?? '') === 'running' && time() - (int) ($state['started'] ?? 0) > 1800) $state = null;   // a run that died

        return Response::json([
            'success' => true,
            'company' => self::row($c) + [
                'watchlists' => DB::table('watchlist_items')->where('com_id', $c->id)->count(),
                'holdings' => DB::table('portfolio_holdings')->where('com_id', $c->id)->count(),
                'trade_buckets' => $buckets,
                'signals' => DB::table('live_signals')->where('com_id', $c->id)->count(),
                'candles' => DB::table('stock_candles')->where('com_id', $c->id)->where('timeframe', 'daily')->count(),
            ],
            'review' => $latest ? self::reviewSummary($latest) : null,
            'history' => $history,
            'state' => $state,
            'ai' => ['key_set' => CompanyReviewer::keySet(), 'model' => CompanyReviewer::fullModel(), 'tech_model' => (string) config('services.openai.tech_model')],
        ], 200);
    }

    /** Start a review in the background (it searches the web and can take a few minutes); the popup polls reviewStatus. */
    public function review(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $c = $this->find($request);
        if (!$c) return $this->fail('That company is not in the list');
        $mode = $request->input('mode') === 'technical' ? 'technical' : 'full';
        if ($mode === 'technical' && $c->financial_rating === null) return $this->fail('There is no full review yet — run a full review first');
        if (!CompanyReviewer::keySet()) return $this->fail('OPENAI_API_KEY is not set. Add it to .env (and save the file); if the config is cached run `php artisan config:clear`.');

        $state = Cache::get(ReviewCompanies::statusKey($c->id));
        if ($state && ($state['state'] ?? '') === 'running' && time() - (int) ($state['started'] ?? 0) < 1800) {
            return Response::json(['success' => true, 'message' => 'A review is already running', 'state' => $state], 200);
        }

        $state = ['state' => 'running', 'started' => time()];
        Cache::put(ReviewCompanies::statusKey($c->id), $state, 3600);

        $log = storage_path('logs/company_review.log');
        $cmd = escapeshellarg(HistoryFetcher::phpBin()) . ' ' . escapeshellarg(base_path('artisan')) . ' companies:review --com=' . (int) $c->id . ' --mode=' . $mode . ' >> ' . escapeshellarg($log) . ' 2>&1';
        exec('nohup sh -c ' . escapeshellarg($cmd) . ' > /dev/null 2>&1 &');

        return Response::json(['success' => true, 'message' => 'Review started', 'state' => $state], 200);
    }

    /** The prompt to paste into ChatGPT / Claude in a browser (no API, no cost). */
    public function reviewPrompt(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $c = $this->find($request);
        if (!$c) return $this->fail('That company is not in the list');

        return Response::json(['success' => true, 'prompt' => (new CompanyReviewer())->manualPrompt($c)], 200);
    }

    /** Save an answer pasted back from ChatGPT / Claude. */
    public function reviewImport(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['text' => 'required|string|max:400000', 'source' => 'required|in:chatgpt,claude,other']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $c = $this->find($request);
        if (!$c) return $this->fail('That company is not in the list');

        try {
            $r = (new CompanyReviewer())->import($c, (string) $request->text, $request->source);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return Response::json(['success' => true, 'message' => "Saved — overall {$r['overall_rating']}", 'review' => $r], 200);
    }

    public function reviewStatus(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $c = $this->find($request);
        if (!$c) return $this->fail('That company is not in the list');
        $state = Cache::get(ReviewCompanies::statusKey($c->id));
        if ($state && ($state['state'] ?? '') === 'running' && time() - (int) ($state['started'] ?? 0) > 1800) {
            $state = ['state' => 'error', 'message' => 'The review did not finish — try again'];
        }
        return Response::json(['success' => true, 'state' => $state], 200);
    }

    /** The printable report page (the latest review, or ?review=ID). */
    public function report(Request $request, int $id)
    {
        $c = Company::findOrFail($id);
        $q = DB::table('company_reviews')->where('com_id', $c->id);
        $r = $request->filled('review') ? $q->where('id', (int) $request->review)->first() : $q->orderByDesc('id')->first();
        abort_if(!$r, 404, 'No AI review yet for this company');

        return view('company_report', ['c' => $c, 'r' => $r, 'rep' => json_decode((string) $r->report, true) ?: [], 'FIN' => CompanyReviewer::FINANCIAL, 'TECH' => CompanyReviewer::TECHNICAL]);
    }

    private function fail(string $message)
    {
        return Response::json(['success' => false, 'message' => $message], 200);
    }
}
