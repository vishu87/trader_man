<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Removes stored candles of companies nothing refers to any more.
 *
 * A company is IN USE (its candles are kept) when it is in the portfolio (any bucket, owned or tracking), in any watchlist,
 * or has a real trade or a paper trade (any status — the Trade Signals page still draws charts for closed ones, and live ones settle against them).
 * Only candles (and the "last synced" bookkeeping) are removed; Fibonacci swings, chart-view dates and signals are left alone.
 */
class CandleCleaner
{
    /** @return array<int, true> com_id => true for every company that must keep its candles */
    public static function inUse(): array
    {
        $keep = [];
        foreach (['portfolio_holdings', 'watchlist_items', 'paper_trades', 'trades'] as $table) {
            foreach (DB::table($table)->whereNotNull('com_id')->distinct()->pluck('com_id') as $id) $keep[(int) $id] = true;
        }
        return $keep;
    }

    /** @return array<int, array{com_id: int, exchange: string, symbol: string, rows: int}> stored companies that nothing uses, biggest first */
    public static function unused(): array
    {
        $keep = self::inUse();
        $companies = Company::byId();
        $out = [];

        foreach (DB::table('stock_candles')->select('com_id', DB::raw('COUNT(*) as n'))->groupBy('com_id')->get() as $r) {
            if (!isset($keep[(int) $r->com_id])) {
                $c = $companies[$r->com_id] ?? null;
                $out[] = ['com_id' => (int) $r->com_id, 'exchange' => $c->exchange ?? '?', 'symbol' => $c->symbol ?? ('#' . $r->com_id), 'rows' => (int) $r->n];
            }
        }

        usort($out, fn ($a, $b) => $b['rows'] <=> $a['rows'] ?: strcmp($a['symbol'], $b['symbol']));
        return $out;
    }

    /**
     * Delete the candles (and sync bookkeeping) of every unused company.
     * The "unused" list is worked out again here, so a symbol added to a watchlist since the preview is never deleted.
     *
     * @return array{symbols: int, rows: int}
     */
    public static function clear(): array
    {
        $symbols = self::unused();
        $rows = 0;

        foreach ($symbols as $s) {
            DB::transaction(function () use ($s, &$rows) {
                $rows += DB::table('stock_candles')->where('com_id', $s['com_id'])->delete();
                DB::table('stock_candle_sync')->where('com_id', $s['com_id'])->delete();
            });
        }

        return ['symbols' => count($symbols), 'rows' => $rows];
    }
}
