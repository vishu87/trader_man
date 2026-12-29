<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Models\Watchlist;
use App\Models\WatchlistItem;
use App\Models\Company;

/**
 * Manual backfill of the IPO watchlist's listing dates from the candles ALREADY stored (the normal route is python/candle_storage.py, which does the
 * same thing for each symbol right after it fetches its candles — see update_listing_date there; keep the two rules in step).
 *
 * The rule: a stock whose FIRST stored daily candle is within the last LISTING_WITHIN_DAYS was listed on that day (Kite has nothing before the
 * listing day), so that candle's date is its listing date — written when the date is empty or different. An older first candle is just the start of
 * our history (the real date is unknown): left alone. A stock with no candles is not listed yet (or not synced): left alone.
 * Only the watchlist named "IPO" is touched.
 */
class IpoListingDates
{
    const LISTING_WITHIN_DAYS = 365;

    /**
     * @return array{checked: int, filled: array, fixed: array, waiting: array, applied: bool}
     *   filled = [symbol => date] set where it was empty, fixed = [symbol => [old, new]] corrected, waiting = IPO rows with no candles yet
     */
    public static function run(bool $apply = true, ?callable $log = null, ?string $today = null): array
    {
        $log = $log ?? fn ($line) => null;
        $out = ['checked' => 0, 'filled' => [], 'fixed' => [], 'waiting' => [], 'applied' => $apply];
        $list = Watchlist::where('name', IpoFetcher::WATCHLIST_NAME)->first();
        if (!$list) return $out;

        $since = date('Y-m-d', strtotime(($today ?? date('Y-m-d')) . ' -' . self::LISTING_WITHIN_DAYS . ' days'));
        $items = WatchlistItem::with('company')->where('watchlist_id', $list->id)->get()->sortBy(fn ($i) => $i->company->symbol)->values();
        $out['checked'] = $items->count();

        foreach ($items as $item) {
            $company = $item->company;
            $first = DB::table('stock_candles')->where('com_id', $company->id)->where('timeframe', 'daily')->min('date');
            $had = $company->listing_date?->toDateString();
            if (!$first) { if ($had === null) { $out['waiting'][] = $company->symbol; $log("{$company->symbol}: no candles yet — not listed (or not synced yet)"); } continue; }
            if ($first < $since || $first === $had) continue;

            if ($had === null) $out['filled'][$company->symbol] = $first; else $out['fixed'][$company->symbol] = [$had, $first];
            $log("{$company->symbol}: " . ($had === null ? "listed {$first}" : "listing date {$had} → {$first}") . ($apply ? '' : ' (dry run)'));
            if ($apply) { $company->listing_date = $first; $company->save(); }
        }

        return $out;
    }
}
