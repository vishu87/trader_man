<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Models\PortfolioAdjustment;
use App\Models\PortfolioBucket;
use App\Models\PortfolioHolding;
use App\Models\ZerodhaTrade;

/**
 * Applies one Zerodha order (an order line on the Zerodha Trades page: partial fills together) to a portfolio bucket's holding, and undoes it.
 *   BUY  : quantity goes up and the average price is re-worked:  (held × avg + bought × price) ÷ (held + bought); a stock not in the bucket is added.
 *   SELL : quantity goes down, the average price stays (selling does not change what the rest cost); sold down to 0 → the stock is removed from the bucket.
 * Every application is written to portfolio_adjustments (before / after), which is what the Zerodha Trades page shows as "Adjusted" and what Undo reverses.
 * An order can be applied once (until that is undone). The order's quantity and price are always read from the stored executions, never from the browser.
 */
class PortfolioAdjust
{
    /** The order behind a list key "exchange|date|symbol|side|order key": its quantity and average price, or null if it is not (or no longer) stored. */
    public static function order(string $key): ?array
    {
        $p = explode('|', $key, 5);
        if (count($p) !== 5) return null;
        [$exchange, $date, $symbol, $side, $orderKey] = $p;

        $rows = ZerodhaTrade::where('exchange', $exchange)->where('trade_date', $date)->where('symbol', $symbol)->where('trade_type', $side)
            ->whereRaw("COALESCE(order_id, CONCAT('t', trade_id)) = ?", [$orderKey])->get();
        if ($rows->isEmpty()) return null;

        $qty = (int) $rows->sum('quantity');
        $value = $rows->sum(fn ($r) => $r->quantity * $r->price);
        return ['key' => $key, 'exchange' => $exchange, 'date' => $date, 'symbol' => $symbol, 'side' => $side, 'qty' => $qty, 'price' => $qty > 0 ? round($value / $qty, 4) : 0.0];
    }

    /** The bucket's holding of this stock: under our own name or under the Zerodha name. */
    public static function holdingIn(int $bucketId, string $symbol): ?PortfolioHolding
    {
        return PortfolioHolding::where('bucket_id', $bucketId)->where(fn ($q) => $q->where('symbol', $symbol)->orWhere('zerodha_symbol', $symbol))->orderBy('id')->first();
    }

    /** The active (not undone) adjustment of an order, if any. */
    public static function appliedTo(string $key): ?PortfolioAdjustment
    {
        return PortfolioAdjustment::where('order_key', $key)->whereNull('undone_at')->first();
    }

    /**
     * What applying would do, without doing it.
     * @return array{ok: bool, message?: string, order?: array, before?: ?array, after?: ?array, created?: bool, removed?: bool, holding?: ?PortfolioHolding}
     */
    public static function plan(string $key, int $bucketId, bool $lock = false): array
    {
        $order = self::order($key);
        if (!$order) return ['ok' => false, 'message' => 'That order is no longer stored'];
        $bucket = PortfolioBucket::find($bucketId);
        if (!$bucket) return ['ok' => false, 'message' => 'Choose a bucket'];
        if ($done = self::appliedTo($key)) return ['ok' => false, 'message' => 'Already applied to bucket "' . $done->bucket_name . '" — undo that first to apply it somewhere else'];

        $q = PortfolioHolding::where('bucket_id', $bucketId)->where(fn ($x) => $x->where('symbol', $order['symbol'])->orWhere('zerodha_symbol', $order['symbol']))->orderBy('id');
        $h = ($lock ? $q->lockForUpdate() : $q)->first();
        if ($h && $h->is_tracking) return ['ok' => false, 'message' => $order['symbol'] . ' is a tracking-only stock in "' . $bucket->name . '" — untrack it first, or choose another bucket'];

        $held = $h ? (int) $h->quantity : 0;
        $avg  = $h ? (float) $h->avg_price : 0.0;
        $before = $h ? ['qty' => $held, 'avg' => round($avg, 4)] : null;

        if ($order['side'] === 'buy') {
            $newQty = $held + $order['qty'];
            $newAvg = round(($held * $avg + $order['qty'] * $order['price']) / $newQty, 4);
            return ['ok' => true, 'order' => $order, 'bucket' => $bucket, 'holding' => $h, 'before' => $before, 'after' => ['qty' => $newQty, 'avg' => $newAvg], 'created' => !$h, 'removed' => false];
        }

        if (!$h) return ['ok' => false, 'message' => $order['symbol'] . ' is not in "' . $bucket->name . '", so there is nothing to sell from it'];
        if ($order['qty'] > $held) return ['ok' => false, 'message' => 'This sells ' . $order['qty'] . ' but "' . $bucket->name . '" holds only ' . $held . ' of ' . $order['symbol']];
        $newQty = $held - $order['qty'];
        return ['ok' => true, 'order' => $order, 'bucket' => $bucket, 'holding' => $h, 'before' => $before, 'after' => ['qty' => $newQty, 'avg' => round($avg, 4)], 'created' => false, 'removed' => $newQty === 0];
    }

    public static function apply(string $key, int $bucketId): array
    {
        return DB::transaction(function () use ($key, $bucketId) {
            $p = self::plan($key, $bucketId, true);
            if (!$p['ok']) return $p;
            $o = $p['order']; $h = $p['holding']; $bucket = $p['bucket'];

            $snapshot = $h ? json_encode($h->only(['bucket_id', 'symbol', 'zerodha_symbol', 'exchange', 'instrument_token', 'quantity', 'avg_price', 'checked', 'is_tracking', 'follow'])) : null;
            if ($p['created']) {
                $h = PortfolioHolding::create(['bucket_id' => $bucketId, 'symbol' => $o['symbol'], 'zerodha_symbol' => $o['symbol'], 'exchange' => $o['exchange'], 'quantity' => $p['after']['qty'], 'avg_price' => $p['after']['avg']]);
            } elseif ($p['removed']) {
                $h->delete();
            } else {
                $h->quantity = $p['after']['qty'];
                $h->avg_price = $p['after']['avg'];
                $h->save();
            }

            $adj = PortfolioAdjustment::create([
                'order_key' => $key, 'exchange' => $o['exchange'], 'symbol' => $o['symbol'], 'side' => $o['side'], 'trade_date' => $o['date'],
                'quantity' => $o['qty'], 'price' => $o['price'], 'bucket_id' => $bucketId, 'bucket_name' => $bucket->name, 'holding_id' => $h->id,   // also when it was just removed: Undo brings it back under the same id, so earlier adjustments of it still find it
                'before_qty' => $p['before']['qty'] ?? 0, 'before_avg' => $p['before']['avg'] ?? 0, 'after_qty' => $p['after']['qty'], 'after_avg' => $p['after']['avg'],
                'holding_created' => $p['created'] ? 1 : 0, 'holding_removed' => $p['removed'] ? 1 : 0, 'holding_snapshot' => $snapshot, 'created_at' => now(),
            ]);

            return ['ok' => true, 'adjustment' => $adj, 'message' => self::describe($adj)];
        });
    }

    public static function undo(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $a = PortfolioAdjustment::lockForUpdate()->find($id);
            if (!$a) return ['ok' => false, 'message' => 'That adjustment no longer exists'];
            if ($a->undone_at) return ['ok' => false, 'message' => 'That adjustment was already undone'];
            $changed = 'The ' . $a->symbol . ' holding in "' . $a->bucket_name . '" has changed since — fix it by hand on the Portfolio page';
            $same = fn ($h) => $h && (int) $h->quantity === (int) $a->after_qty && abs((float) $h->avg_price - (float) $a->after_avg) < 0.0001;

            if ($a->holding_removed) {
                if (PortfolioHolding::where('bucket_id', $a->bucket_id)->where('symbol', $a->symbol)->exists()) return ['ok' => false, 'message' => $a->symbol . ' has been added to "' . $a->bucket_name . '" again since — fix it by hand on the Portfolio page'];
                $snap = json_decode((string) $a->holding_snapshot, true);
                if (!$snap) return ['ok' => false, 'message' => 'The old holding was not kept, so it cannot be restored'];
                $snap['id'] = PortfolioHolding::where('id', $a->holding_id)->exists() ? null : $a->holding_id;
                if ($snap['id'] === null) unset($snap['id']);
                PortfolioHolding::create($snap);
            } else {
                $h = PortfolioHolding::lockForUpdate()->find($a->holding_id);
                if (!$same($h)) return ['ok' => false, 'message' => $changed];
                if ($a->holding_created) $h->delete();
                else { $h->quantity = $a->before_qty; $h->avg_price = $a->before_avg; $h->save(); }
            }

            $a->undone_at = now();
            $a->save();
            return ['ok' => true, 'message' => 'Undone — ' . $a->symbol . ' in "' . $a->bucket_name . '" is back to ' . ($a->holding_created ? 'not being there' : $a->before_qty . ' @ ' . number_format((float) $a->before_avg, 2))];
        });
    }

    public static function describe(PortfolioAdjustment $a): string
    {
        $verb = $a->side === 'buy' ? 'Bought' : 'Sold';
        $end  = $a->holding_removed ? 'removed from "' . $a->bucket_name . '" (all sold)' : 'now ' . $a->after_qty . ' @ ' . number_format((float) $a->after_avg, 2) . ' in "' . $a->bucket_name . '"';
        return "{$verb} {$a->quantity} × {$a->symbol} applied — {$end}";
    }
}
