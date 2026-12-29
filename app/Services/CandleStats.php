<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Candle coverage per company (how many daily candles, latest date) in one grouped query.
 */
class CandleStats
{
    /**
     * @param array $symbols rows carrying a 'com_id'
     * @return array<string, array{daily: int, last: ?string}> keyed 'NSE:INFY'
     */
    public static function forSymbols(array $symbols): array
    {
        $ids = array_values(array_filter(array_unique(array_column($symbols, 'com_id'))));
        if (!$ids) return [];

        $rows = DB::table('stock_candles')
            ->select('com_id', DB::raw('COUNT(*) as c'), DB::raw('MAX(`date`) as last'))
            ->where('timeframe', 'daily')->whereIn('com_id', $ids)
            ->groupBy('com_id')->get();

        $out = [];
        foreach ($rows as $r) {
            $out[Company::key($r->com_id)] = ['daily' => (int) $r->c, 'last' => $r->last];
        }
        return $out;
    }
}
