<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * "Yellow candle" flags on the watchlist (watchlist_items.yellow_weekly / yellow_monthly), worked out from the candles ALREADY stored.
 * The normal route is python/candle_storage.py, which sets them for each symbol right after fetching its candles (update_yellow_flags there);
 * this is the manual backfill. Keep the rule in step with the chart (ChartOptions.js volumeColor) and with the Python.
 *
 * Yellow = the chart's yellow volume bar: an UP candle (close >= open) whose volume is more than VOLUME_X times its 21-period volume average
 * (stock_candles.volume_ma21). Value per timeframe: 2 = the latest (current) candle is yellow, 1 = the one before it was, 0 = neither.
 */
class YellowCandles
{
    const VOLUME_X = 3;
    const TIMEFRAMES = ['weekly' => 'yellow_weekly', 'monthly' => 'yellow_monthly'];

    public static function isYellow(float $open, float $close, float $volume, ?float $ma): bool
    {
        return $ma !== null && $ma > 0 && $close >= $open && $volume > $ma * self::VOLUME_X;
    }

    /** @return array{weekly: int, monthly: int} the flags of one symbol */
    public static function flags(string $exchange, string $symbol): array
    {
        $out = [];
        foreach (array_keys(self::TIMEFRAMES) as $tf) {
            $rows = DB::table('stock_candles')->where('exchange', $exchange)->where('symbol', $symbol)->where('timeframe', $tf)
                ->orderByDesc('date')->limit(2)->get(['open', 'close', 'volume', 'volume_ma21'])
                ->map(fn ($r) => self::isYellow((float) $r->open, (float) $r->close, (float) $r->volume, $r->volume_ma21 !== null ? (float) $r->volume_ma21 : null))->all();
            $out[$tf] = !empty($rows[0]) ? 2 : (!empty($rows[1]) ? 1 : 0);
        }
        return $out;
    }

    /**
     * Set the flags of every watchlist symbol from the stored candles.
     * @return array{symbols: int, changed: int, yellow_weekly: int, yellow_monthly: int}
     */
    public static function run(bool $apply = true): array
    {
        $out = ['symbols' => 0, 'changed' => 0, 'yellow_weekly' => 0, 'yellow_monthly' => 0];
        $have = [];
        foreach (DB::table('watchlist_items')->get(['exchange', 'symbol', 'yellow_weekly', 'yellow_monthly']) as $r) $have[$r->exchange . ':' . $r->symbol][] = [(int) $r->yellow_weekly, (int) $r->yellow_monthly];

        foreach ($have as $key => $rows) {
            [$exchange, $symbol] = explode(':', $key, 2);
            $f = self::flags($exchange, $symbol);
            $out['symbols']++;
            if ($f['weekly'] > 0) $out['yellow_weekly']++;
            if ($f['monthly'] > 0) $out['yellow_monthly']++;
            if (array_filter($rows, fn ($x) => $x !== [$f['weekly'], $f['monthly']])) {
                $out['changed']++;
                if ($apply) DB::table('watchlist_items')->where('exchange', $exchange)->where('symbol', $symbol)->update(['yellow_weekly' => $f['weekly'], 'yellow_monthly' => $f['monthly']]);
            }
        }
        return $out;
    }
}
