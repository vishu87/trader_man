<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use App\Models\User;
use App\Models\Company;
use App\Models\Trade;
use App\Models\TradeBucket;
use App\Models\TradeAction;
use App\Models\ZerodhaTrade;
use App\Services\CompanyEditor;
use App\Services\KiteService;
use App\Services\TradeLedger;

/**
 * Real trades: you add a stock, then record every buy and sell you actually made. Quantity held, average cost and profit / loss
 * (realised on what was sold, unrealised on what is left at the live price) come from App\Services\TradeLedger.
 * Trades are grouped in buckets (App\Models\TradeBucket); a stock can be in a bucket once. Nothing here places an order.
 */
class TradesController extends Controller
{
    public function index()
    {
        return Inertia::render('Trades/Index')->withViewData(['sidebar' => 'trades']);
    }

    private function fail(string $message)
    {
        return Response::json(['success' => false, 'message' => $message], 200);
    }

    private function ok(string $message, array $extra = [])
    {
        return Response::json(['success' => true, 'message' => $message] + $extra, 200);
    }

    private function actionsOf(int $tradeId): array
    {
        return TradeAction::where('trade_id', $tradeId)->get()->map(fn ($a) => self::actionArray($a))->all();
    }

    private static function actionArray(TradeAction $a): array
    {
        return [
            'id' => $a->id, 'side' => $a->side, 'qty' => (int) $a->qty, 'price' => (float) $a->price, 'charges' => (float) $a->charges,
            'action_date' => substr((string) $a->action_date, 0, 10), 'notes' => $a->notes,
        ];
    }

    // ─── API: everything the page needs ──────────────────────────────────────

    public function list(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $trades  = Trade::get()->sortBy([fn ($a, $b) => strcmp((string) $a->symbol, (string) $b->symbol), fn ($a, $b) => $b->id <=> $a->id])->values();
        $actions = TradeAction::whereIn('trade_id', $trades->pluck('id'))->get()->groupBy('trade_id');

        // live prices only for what is still held; the last stored close stands in when Kite has none
        $held = [];
        $ledgers = [];
        foreach ($trades as $t) {
            $ledgers[$t->id] = TradeLedger::compute(($actions[$t->id] ?? collect())->map(fn ($a) => self::actionArray($a))->all());
            if ($ledgers[$t->id]['qty'] > 0) $held[$t->kite_key] = true;
        }
        $kite = KiteService::getLtps(array_keys($held), $request->boolean('refresh'));

        $rows = $trades->map(function ($t) use ($ledgers, $kite, $held) {
            $led = $ledgers[$t->id];
            $key = $t->kite_key;
            $ltp = isset($held[$key]) ? ($kite['ltps'][$key] ?? KiteService::NO_LTP) : KiteService::NO_LTP;

            $price = null; $source = null;
            if ($led['qty'] > 0) {
                if ($ltp > 0)                                   { $price = (float) $ltp; $source = 'ltp'; }
                elseif (($close = self::lastClose($t)) !== null) { $price = $close;       $source = 'close'; }
            }
            $mark = TradeLedger::mark($led, $price);

            return [
                'id' => $t->id, 'exchange' => $t->exchange, 'symbol' => $t->symbol, 'com_id' => $t->com_id, 'ai_track' => (int) ($t->company->ai_track ?? 0),
                'technical_rating' => ($t->company->technical_rating ?? null) !== null ? (float) $t->company->technical_rating : null,
                'tech_reviewed_at' => $t->company->ai_tech_reviewed_at ? substr((string) $t->company->ai_tech_reviewed_at, 0, 10) : null, 'bucket_id' => (int) $t->bucket_id, 'notes' => $t->notes,
                'qty' => $led['qty'], 'avg_price' => $led['avg_price'], 'invested' => $led['invested'],
                'bought_qty' => $led['bought_qty'], 'bought_value' => $led['bought_value'], 'sold_qty' => $led['sold_qty'], 'sold_value' => $led['sold_value'],
                'realised' => $led['realised'], 'realised_gross' => $led['realised_gross'], 'charges' => $led['charges'],
                'ltp' => $ltp, 'price' => $mark['price'], 'price_source' => $source, 'value' => $mark['value'],
                'unrealised' => $mark['unrealised'], 'unrealised_pct' => $mark['unrealised_pct'], 'total' => $mark['total'], 'return_pct' => $mark['return_pct'],
                'first_date' => $led['rows'] ? $led['rows'][0]['action_date'] : null,
                'last_date' => $led['rows'] ? end($led['rows'])['action_date'] : null,
                'actions' => $led['rows'],
            ];
        })->values();

        return Response::json([
            'success'   => true,
            'trades'    => $rows,
            'summary'   => self::summary($rows),
            'buckets'   => TradeBucket::orderBy('sort_order')->orderBy('id')->get()->map(fn ($b) => [
                'id' => $b->id, 'name' => $b->name, 'count' => $rows->where('bucket_id', $b->id)->count(),
                'summary' => self::summary($rows->where('bucket_id', $b->id)),
            ])->values(),
            'ltp_error' => $kite['error'] ?? null,
        ], 200);
    }

    /** Totals over a set of trade rows. Unrealised / value skip trades that have no price at all and say how many. */
    public static function summary($rows): array
    {
        $priced   = $rows->filter(fn ($r) => $r['qty'] === 0 || $r['price'] !== null);
        $unpriced = $rows->reject(fn ($r) => $r['qty'] === 0 || $r['price'] !== null);
        return [
            'trades'     => $rows->count(),
            'holding'    => $rows->where('qty', '>', 0)->count(),
            'invested'   => round($rows->sum('invested'), 2),
            'value'      => round($priced->sum(fn ($r) => $r['value'] ?? 0), 2),
            'unrealised' => round($priced->sum(fn ($r) => $r['unrealised'] ?? 0), 2),
            'realised'   => round($rows->sum('realised'), 2),
            'total'      => round($priced->sum(fn ($r) => $r['total'] ?? 0) + $unpriced->sum('realised'), 2),
            'no_price'   => $unpriced->count(),
        ];
    }

    private static function lastClose(Trade $t): ?float
    {
        $c = DB::table('stock_candles')->where('com_id', $t->com_id)->where('timeframe', 'daily')->orderByDesc('date')->value('close');
        return $c !== null ? (float) $c : null;
    }

    // ─── API: trades ─────────────────────────────────────────────────────────

    /** Add a trade for a stock, optionally with its first buy. With `id` it edits the notes. */
    public function save(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), [
            'id'        => 'nullable|integer',
            'bucket_id' => 'required_without:id|nullable|integer',
            'symbol'    => 'required_without_all:id,com_id|nullable|string|max:50',
            'exchange'  => 'nullable|in:NSE,BSE',
            'notes'     => 'nullable|string|max:500',
            'qty'       => 'nullable|integer|min:1',
            'price'     => 'nullable|numeric|gt:0',
            'charges'   => 'nullable|numeric|min:0',
            'action_date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
        ], ['action_date.before_or_equal' => 'The date cannot be in the future']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        // notes only
        if ($request->filled('id')) {
            $trade = Trade::find($request->id);
            if (!$trade) return $this->fail('That trade no longer exists');
            $trade->update(['notes' => trim((string) $request->notes) ?: null, 'updated_at' => now()]);
            return $this->ok('Saved');
        }

        $bucket = TradeBucket::find($request->bucket_id);
        if (!$bucket) return $this->fail('Pick a bucket for the trade');

        $pick = CompanyEditor::forAdd($request);   // the picked company, or a typed one; a new symbol is only added after the user confirmed
        if ($pick['error'])   return $this->fail($pick['error']);
        if ($pick['confirm']) return Response::json(['success' => false, 'needs_confirm' => true, 'message' => $pick['confirm']], 200);
        $company = $pick['company'];
        if (Trade::where('com_id', $company->id)->where('bucket_id', $bucket->id)->exists()) {
            return $this->fail("{$company->exchange}:{$company->symbol} is already in the {$bucket->name} bucket — add its buys and sells there");
        }

        $hasFirst = $request->filled('qty') || $request->filled('price');
        if ($hasFirst && !($request->filled('qty') && $request->filled('price'))) {
            return $this->fail('For a first buy, enter both the quantity and the price (or leave both empty)');
        }

        $trade = DB::transaction(function () use ($request, $company, $bucket, $hasFirst) {
            $trade = Trade::create([
                'com_id' => $company->id, 'bucket_id' => $bucket->id,
                'notes' => trim((string) $request->notes) ?: null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($hasFirst) {
                TradeAction::create([
                    'trade_id' => $trade->id, 'side' => 'buy', 'qty' => (int) $request->qty, 'price' => (float) $request->price,
                    'charges' => (float) ($request->charges ?: 0), 'action_date' => $request->action_date ?: today()->toDateString(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $trade;
        });

        return $this->ok("{$company->symbol} added", ['id' => $trade->id]);
    }

    /**
     * Recent Zerodha trades of ONE symbol (buys and sells, newest first, partial fills of one order summed) to pick from in the
     * Record buy / sell drawer. It only PREFILLS the form — nothing is linked or tracked afterwards.
     */
    public function zerodhaOrders(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['symbol' => 'required|string|max:50', 'exchange' => 'nullable|in:NSE,BSE']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $orderKey = "COALESCE(order_id, CONCAT('t', trade_id))";
        $orders = ZerodhaTrade::where('com_id', Company::lookup($request->symbol, $request->exchange ?: 'NSE')->id ?? 0)
            ->selectRaw("trade_date, trade_type, {$orderKey} AS order_key, SUM(quantity) AS qty, SUM(quantity * price) AS value, MAX(executed_at) AS last_at")
            ->groupBy('trade_date', 'trade_type', DB::raw($orderKey))
            ->orderByDesc('trade_date')->orderByDesc('last_at')->limit(15)->get();

        $list = $orders->map(fn ($o) => [
            'key'   => substr((string) $o->trade_date, 0, 10) . '|' . $o->trade_type . '|' . $o->order_key,
            'side'  => $o->trade_type === 'sell' ? 'sell' : 'buy',
            'date'  => substr((string) $o->trade_date, 0, 10),
            'qty'   => (int) $o->qty,
            'price' => $o->qty > 0 ? round($o->value / $o->qty, 2) : 0,
        ])->values();

        return Response::json(['success' => true, 'orders' => $list], 200);
    }

    /** The buckets, each flagged when the given company (com_id, or symbol + exchange) already has a trade in it — for "add to a trade bucket" pickers. */
    public function buckets(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $c = $request->filled('com_id') ? Company::find((int) $request->com_id) : ($request->filled('symbol') ? Company::lookup((string) $request->symbol, $request->input('exchange') ?: 'NSE') : null);
        $in = $c ? Trade::where('com_id', $c->id)->pluck('bucket_id')->map(fn ($b) => (int) $b)->all() : [];

        return Response::json(['success' => true, 'com_id' => $c->id ?? null, 'buckets' => TradeBucket::orderBy('sort_order')->orderBy('id')->get()->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'has' => in_array($b->id, $in, true)])->values()], 200);
    }

    /** Move a trade to another bucket. */
    public function move(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['id' => 'required|integer', 'bucket_id' => 'required|integer']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $trade  = Trade::find($request->id);
        $bucket = TradeBucket::find($request->bucket_id);
        if (!$trade)  return $this->fail('That trade no longer exists');
        if (!$bucket) return $this->fail('That bucket no longer exists');
        if ((int) $trade->bucket_id === $bucket->id) return $this->ok('Already there');

        if (Trade::where('com_id', $trade->com_id)->where('bucket_id', $bucket->id)->exists()) {
            return $this->fail("{$trade->exchange}:{$trade->symbol} already has a trade in the {$bucket->name} bucket");
        }

        $trade->update(['bucket_id' => $bucket->id, 'updated_at' => now()]);

        return $this->ok("{$trade->symbol} moved to {$bucket->name}");
    }

    // ─── API: buckets ────────────────────────────────────────────────────────

    /** Create a bucket, or (with `id`) rename it. */
    public function bucketSave(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['id' => 'nullable|integer', 'name' => 'required|string|max:80']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $name = trim($request->name);
        if ($name === '') return $this->fail('Give the bucket a name');
        if (TradeBucket::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->where('id', '!=', (int) $request->id)->exists()) {
            return $this->fail("A bucket called \"{$name}\" already exists");
        }

        if ($request->filled('id')) {
            $bucket = TradeBucket::find($request->id);
            if (!$bucket) return $this->fail('That bucket no longer exists');
            $bucket->update(['name' => $name, 'updated_at' => now()]);
        } else {
            $bucket = TradeBucket::create(['name' => $name, 'sort_order' => (int) TradeBucket::max('sort_order') + 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $this->ok('Saved', ['id' => $bucket->id]);
    }

    /** Delete an empty bucket. */
    public function bucketDelete(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['id' => 'required|integer']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $bucket = TradeBucket::find($request->id);
        if (!$bucket) return $this->fail('That bucket no longer exists');
        $n = Trade::where('bucket_id', $bucket->id)->count();
        if ($n) return $this->fail("The {$bucket->name} bucket still has {$n} trade" . ($n === 1 ? '' : 's') . " — move or delete them first");

        $bucket->delete();

        return $this->ok("{$bucket->name} deleted");
    }

    public function delete(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['id' => 'required|integer']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $trade = Trade::find($request->id);
        if (!$trade) return $this->fail('That trade no longer exists');

        DB::transaction(function () use ($trade) {
            TradeAction::where('trade_id', $trade->id)->delete();
            $trade->delete();
        });

        return $this->ok("{$trade->symbol} deleted");
    }

    // ─── API: the buys and sells of a trade ──────────────────────────────────

    /** Record a buy or a sell, or (with `id`) change one. Refused if the sequence would ever sell more than was held. */
    public function actionSave(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), [
            'id'          => 'nullable|integer',
            'trade_id'    => 'required|integer',
            'side'        => 'required|in:buy,sell',
            'qty'         => 'required|integer|min:1',
            'price'       => 'required|numeric|gt:0',
            'charges'     => 'nullable|numeric|min:0',
            'action_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'notes'       => 'nullable|string|max:255',
        ], [
            'qty.integer' => 'Quantity must be a whole number of shares', 'action_date.before_or_equal' => 'The date cannot be in the future',
            'action_date.required' => 'Pick the date', 'price.gt' => 'The price must be above zero', 'qty.min' => 'Quantity must be at least 1',
        ]);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $trade = Trade::find($request->trade_id);
        if (!$trade) return $this->fail('That trade no longer exists');

        $new = [
            'id' => $request->filled('id') ? (int) $request->id : null, 'side' => $request->side, 'qty' => (int) $request->qty, 'price' => (float) $request->price,
            'charges' => (float) ($request->charges ?: 0), 'action_date' => $request->action_date,
        ];

        // the whole sequence, as it would be after this change, must never go below zero shares
        $others = array_values(array_filter($this->actionsOf($trade->id), fn ($a) => $a['id'] !== $new['id']));
        if ($problem = TradeLedger::problem(array_merge($others, [$new]))) return $this->fail($problem);

        $values = ['side' => $new['side'], 'qty' => $new['qty'], 'price' => $new['price'], 'charges' => $new['charges'],
                   'action_date' => $new['action_date'], 'notes' => trim((string) $request->notes) ?: null, 'updated_at' => now()];

        if ($new['id'] !== null) {
            $action = TradeAction::where('id', $new['id'])->where('trade_id', $trade->id)->first();
            if (!$action) return $this->fail('That entry no longer exists');
            $action->update($values);
        } else {
            TradeAction::create(['trade_id' => $trade->id, 'created_at' => now()] + $values);
        }
        $trade->update(['updated_at' => now()]);

        return $this->ok(ucfirst($new['side']) . ' ' . ($new['id'] !== null ? 'updated' : 'recorded'));
    }

    public function actionDelete(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $validator = Validator::make($request->all(), ['id' => 'required|integer']);
        if (!$validator->passes()) return $this->fail($validator->errors()->first());

        $action = TradeAction::find($request->id);
        if (!$action) return $this->fail('That entry no longer exists');

        // removing a buy that later sells depend on would leave those sells with nothing to sell
        $rest = array_values(array_filter($this->actionsOf($action->trade_id), fn ($a) => $a['id'] !== $action->id));
        if ($problem = TradeLedger::problem($rest)) return $this->fail("Can't delete it: " . lcfirst($problem));

        $action->delete();

        return $this->ok('Deleted');
    }

    /**
     * Refresh the candles of the trades' symbols only (all buckets, or one with bucket_id) (forced, and only the days after the last stored one — today's candle
     * while the market is open). For checking the day's candles between the full runs.
     */
    public function sync(Request $request)
    {
        User::AuthenticateUser($request->header('apiToken'));

        $symbols = Trade::when($request->filled('bucket_id'), fn ($q) => $q->where('bucket_id', (int) $request->bucket_id))->get()->map(fn ($t) => $t->zerodha_symbol)->unique()->values()->all();
        if (!$symbols) return $this->fail('There are no trades to sync');

        $tok = \App\Services\KiteService::syncToken();
        if (!$tok['ok']) return $this->fail($tok['message']);

        $result = \App\Services\CandleSyncService::startInBackground(implode(',', $symbols), true, true);
        return Response::json(['success' => $result['started'], 'message' => $result['started'] ? 'Syncing ' . count($symbols) . ' symbol' . (count($symbols) === 1 ? '' : 's') : $result['message'], 'symbols' => count($symbols)], 200);
    }
}
