<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Models\Watchlist;
use App\Models\Company;
use App\Models\WatchlistItem;

/**
 * Keeps the "IPO" watchlist up to date from Screener's recent-IPO list (https://www.screener.in/ipo/recent/).
 *
 * A NOTE ON GOOD MANNERS: Screener's robots.txt disallows `/*?page=`, i.e. the paginated URLs this job uses.
 * robots.txt is a request, not a technical block, so this is a personal-use job kept deliberately light:
 *   - it says who it is (honest User-Agent) instead of pretending to be a browser,
 *   - it waits between requests,
 *   - it fetches just the newest 2 pages a day (recent IPOs only; older ones are not needed),
 *   - on a 403 / 429 it stops immediately — it never retries around a block.
 * If Screener ever objects, stop the schedule (routes/console.php) and remove the job.
 */
class IpoFetcher
{
    const WATCHLIST_NAME = 'IPO';
    const URL            = 'https://www.screener.in/ipo/recent/';
    const USER_AGENT     = 'TraderMan-IPO-Fetcher/1.0 (personal portfolio tool)';

    const DEFAULT_PAGES    = 2;     // the newest pages are all a run needs: only RECENT IPOs matter
    const MAX_PAGES        = 20;    // safety cap for a manual --pages=N
    const DELAY_SECONDS    = 3;     // pause between page requests

    // ─── Orchestration ───────────────────────────────────────────────────────

    /**
     * Fetch the newest IPO pages and add the ones that have listed to the IPO watchlist (see import()).
     * @param int|null      $pages   how many pages to fetch (default DEFAULT_PAGES = the newest 2)
     * @param callable|null $log     fn(string $line)
     * @param int           $delay   seconds between requests
     * @param bool          $dry     only count what would change
     * @return array{success: bool, message: string, added: int, updated: int, pages: int, skipped: int, removed: int, kept_sme: array}
     */
    public static function run(?int $pages = null, ?callable $log = null, int $delay = self::DELAY_SECONDS, bool $dry = false): array
    {
        $log = $log ?? fn ($line) => null;
        $limit = min(max(1, $pages ?: self::DEFAULT_PAGES), self::MAX_PAGES);

        $log('Fetching the newest ' . $limit . ' page(s) of recent IPOs');

        $totals = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'removed' => 0, 'kept_sme' => [], 'pages' => 0];
        $today  = Carbon::today();

        for ($page = 1; $page <= $limit; $page++) {
            if ($page > 1 && $delay > 0) sleep($delay);

            try {
                $html = self::fetchPage($page);
            } catch (\Throwable $e) {
                return $totals + ['success' => false, 'message' => "Page {$page}: " . $e->getMessage()];
            }

            $rows = self::parse($html, $today);

            // the first page tells us how many pages exist; never ask for more than that
            if ($page === 1) {
                $limit = min($limit, max(1, self::lastPage($html)));
            }

            if (!$rows) {
                $log("Page {$page}: no rows — stopping");
                break;
            }

            $result = self::import($rows, null, true, $dry);
            $totals['added']   += $result['added'];
            $totals['updated'] += $result['updated'];
            $totals['skipped'] += $result['skipped'];
            $totals['removed'] += $result['removed'];
            $totals['kept_sme'] = array_merge($totals['kept_sme'], $result['kept_sme']);
            $totals['pages']++;

            $log("Page {$page}/{$limit}: " . count($rows) . " rows — {$result['added']} added, {$result['updated']} updated, {$result['removed']} SME " . ($dry ? 'would be ' : '') . "removed, {$result['skipped']} skipped (no symbol, SME, or not listed yet)");
        }

        return $totals + ['success' => true, 'message' => ($dry ? '[dry run] ' : '') . "{$totals['added']} added, {$totals['updated']} updated, {$totals['removed']} SME " . ($dry ? 'would be ' : '') . "removed over {$totals['pages']} page(s)" . ($totals['kept_sme'] ? ' — ' . count($totals['kept_sme']) . ' SME kept because you saved notes / prices on them: ' . implode(', ', $totals['kept_sme']) : '')];
    }

    // ─── HTTP ────────────────────────────────────────────────────────────────

    public static function fetchPage(int $page): string
    {
        $response = Http::withUserAgent(self::USER_AGENT)->timeout(25)->get(self::URL, ['page' => $page]);

        // a block is a block — do not retry, do not disguise the request
        if (in_array($response->status(), [403, 429], true)) {
            throw new \RuntimeException('Screener answered HTTP ' . $response->status() . ' (blocked / rate limited) — stopping, nothing was retried');
        }
        if (!$response->successful()) {
            throw new \RuntimeException('Screener answered HTTP ' . $response->status());
        }

        return $response->body();
    }

    // ─── Parsing ─────────────────────────────────────────────────────────────

    /**
     * @return array<int, array{name: string, symbol: ?string, exchange: ?string, listing_date: ?string, raw_date: string, sme: bool}>
     *         symbol is null for IPOs Screener only knows by an internal id (not tradable yet).
     */
    public static function parse(string $html, Carbon $today): array
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        $xp = new \DOMXPath($dom);
        $trs = $xp->query('//table[.//th[contains(normalize-space(.), "Listing Date")]]//tr[td]');

        $rows = [];
        foreach ($trs as $tr) {
            $cells = $xp->query('./td', $tr);
            if ($cells->length < 2) continue;

            $link = $xp->query('.//a[starts-with(@href, "/company/")]', $cells->item(0))->item(0);
            if (!$link) continue;

            $name = trim(preg_replace('/\s+/', ' ', $xp->query('.//span', $link)->item(0)->textContent ?? $link->textContent));
            $raw  = trim(preg_replace('/\s+/', ' ', $cells->item(1)->textContent));

            [$symbol, $exchange] = self::symbolFromHref($link->getAttribute('href'));

            // Screener tags SME-platform issues with an "SME" badge next to the name
            $sme = $xp->query('.//span[contains(concat(" ", normalize-space(@class), " "), " badge ")][normalize-space(.)="SME"]', $cells->item(0))->length > 0;

            $rows[] = [
                'sme'          => $sme,
                'name'         => $name,
                'symbol'       => $symbol,
                'exchange'     => $exchange,
                'listing_date' => self::parseListingDate($raw, $today),
                'raw_date'     => $raw,
            ];
        }

        return $rows;
    }

    /** Highest page number linked from the pagination (1 when there is none). */
    public static function lastPage(string $html): int
    {
        preg_match_all('/[?&]page=(\d+)/', $html, $m);
        $pages = array_filter(array_map('intval', $m[1] ?? []), fn ($p) => $p <= self::MAX_PAGES);
        return $pages ? max($pages) : 1;
    }

    /**
     * "/company/VPFL/" → NSE:VPFL      "/company/545020/" → BSE:545020 (BSE-only scrip code)
     * "/company/HGSINDIALT/consolidated/" → NSE:HGSINDIALT      "/company/id/1286279/" → no symbol yet
     *
     * @return array{0: ?string, 1: ?string} [symbol, exchange]
     */
    public static function symbolFromHref(string $href): array
    {
        $slug = trim(rawurldecode(substr($href, strlen('/company/'))), '/');
        $slug = preg_replace('#/(consolidated|standalone)$#i', '', $slug);

        if ($slug === '' || str_contains($slug, '/')) {   // "id/1286279" and anything else we do not understand
            return [null, null];
        }

        $symbol = strtoupper($slug);
        if (!preg_match('/^[A-Z0-9&\-\._ ]{1,50}$/', $symbol)) {
            return [null, null];
        }

        return [$symbol, ctype_digit($symbol) ? 'BSE' : 'NSE'];
    }

    /** "11 Nov 2026", "today", "yesterday", "tomorrow", "3 days ago", "in 2 days" → Y-m-d; anything else → null (never guessed). */
    public static function parseListingDate(string $raw, Carbon $today): ?string
    {
        $s = strtolower(trim($raw));

        if ($s === 'today')     return $today->toDateString();
        if ($s === 'yesterday') return $today->copy()->subDay()->toDateString();
        if ($s === 'tomorrow')  return $today->copy()->addDay()->toDateString();
        if (preg_match('/^(\d+)\s+days?\s+ago$/', $s, $m)) return $today->copy()->subDays((int) $m[1])->toDateString();
        if (preg_match('/^in\s+(\d+)\s+days?$/', $s, $m))   return $today->copy()->addDays((int) $m[1])->toDateString();

        try {
            $date = Carbon::createFromFormat('!d M Y', trim($raw));
            // createFromFormat is forgiving ("31 Feb" rolls over); only accept a date that reads back the same
            return $date && strtolower($date->format('d M Y')) === $s ? $date->toDateString() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ─── Saving ──────────────────────────────────────────────────────────────

    /**
     * Upsert into the IPO watchlist (created on first use). An existing row only gets its name / listing date
     * refreshed — your buy price, stop loss and follow flag are never touched.
     *
     * @param Watchlist|null $list            target watchlist; null = the one named "IPO" (created on first use)
     * @param bool           $updateExisting  false = add-only: symbols already in the list are left exactly as they are
     * A NEW symbol is added only once it is listed (listing date known and not after today); upcoming / open IPOs are skipped and picked up by a later run.
     * SME-platform IPOs (row['sme'] = true) are not wanted: never added, and one already in the list is DELETED — unless you saved something on it
     * (buy price, stop loss, comment, star rating, follow), which is kept and reported in kept_sme.
     * @return array{added: int, updated: int, skipped: int, existing: int, removed: int, kept_sme: string[]}  skipped = no symbol, SME, or not listed yet; existing = rows whose symbol was already there
     */
    public static function import(array $rows, ?Watchlist $list = null, bool $updateExisting = true, bool $dry = false): array
    {
        $list = $list ?? Watchlist::firstOrCreate(['name' => self::WATCHLIST_NAME]);
        $added = $updated = $skipped = $existing = $removed = 0;
        $keptSme = [];
        $today = Carbon::today()->toDateString();

        DB::transaction(function () use ($rows, $list, $updateExisting, $today, $dry, &$added, &$updated, &$skipped, &$existing, &$removed, &$keptSme) {
            foreach ($rows as $row) {
                if ($row['symbol'] === null) {
                    $skipped++;
                    continue;
                }

                $company = Company::lookup($row['symbol'], $row['exchange']);
                $item = $company ? WatchlistItem::where('watchlist_id', $list->id)->where('com_id', $company->id)->first() : null;

                if (!empty($row['sme'])) {
                    if (!$item) { $skipped++; continue; }
                    if ($item->buy_price !== null || $item->stop_loss !== null || $item->follow || $item->rating || trim((string) $item->comment) !== '') {
                        $keptSme[] = $company->symbol;
                    } else {
                        if (!$dry) $item->delete();
                        $removed++;
                    }
                    continue;
                }

                if (!$item) {
                    // only IPOs that are LISTED get into the list: a date still ahead of us, or none yet, means it is upcoming / open / not trading
                    if ($row['listing_date'] === null || $row['listing_date'] > $today) {
                        $skipped++;
                        continue;
                    }
                    if (!$dry) {
                        // the company is the central record (name + listing date live there); a symbol we have not seen becomes a new company
                        $company = Company::resolve($row['symbol'], $row['exchange'], ['name' => mb_substr($row['name'], 0, 150), 'listing_date' => $row['listing_date']]);
                        WatchlistItem::create(['watchlist_id' => $list->id, 'com_id' => $company->id]);
                    }
                    $added++;
                    continue;
                }

                $existing++;
                if (!$updateExisting) continue;

                $name = mb_substr($row['name'], 0, 150);
                $changed = ($company->name !== $name) || ($row['listing_date'] !== null && (string) $company->listing_date?->toDateString() !== $row['listing_date']);
                if ($changed) {
                    $company->name = $name;
                    // a date we could not read must never wipe a good one
                    if ($row['listing_date'] !== null) $company->listing_date = $row['listing_date'];
                    if (!$dry) $company->save();
                    $updated++;
                }
            }
        });

        return ['added' => $added, 'updated' => $updated, 'skipped' => $skipped, 'existing' => $existing, 'removed' => $removed, 'kept_sme' => $keptSme];
    }
}
