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
            'page' => 'nullable|integer|min:1', 'sort' => 'nullable|in:symbol,name,listing_date,id', 'dir' => 'nullable|in:asc,desc',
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
            'zerodha_symbol' => 'nullable|string|max:50', 'name' => 'nullable|string|max:150', 'isin' => 'nullable|string|max:20', 'listing_date' => 'nullable|date_format:Y-m-d',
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

        $err = CompanyEditor::update($c, $request->only(['symbol', 'exchange', 'zerodha_symbol', 'name', 'isin', 'listing_date']));
        if ($err) {
            if (!$request->filled('id')) $c->delete();   // a new company that failed validation is not kept half-made
            return $this->fail($err);
        }

        return Response::json(['success' => true, 'message' => $request->filled('id') ? 'Company updated' : 'Company added', 'company' => self::row($c->fresh())], 200);
    }

    private function fail(string $message)
    {
        return Response::json(['success' => false, 'message' => $message], 200);
    }
}
