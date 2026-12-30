<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\CompanyReviewer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * AI-review the companies that are in the Trades table (any bucket). Two kinds of review, to keep the cost down:
 *   FULL       web research + everything (about $0.4-1 each) — when there is no full review yet, or the last one is older than --full-months (3)
 *   TECHNICAL  our own candles / signals / Fibs only, a small model (a few cents) — when the last review of any kind is older than --months (1)
 *
 *   php artisan companies:review                 everything that is due, each in the right mode
 *   php artisan companies:review --limit=5       at most 5 (never reviewed first, then the oldest)
 *   php artisan companies:review --dry-run       only list who is due and in which mode
 *   php artisan companies:review --mode=full     force the kind (full | technical | auto); with --com it defaults to full
 *   php artisan companies:review --com=123       one company, due or not (this is what the popup's buttons run)
 * Needs OPENAI_API_KEY in .env. Not scheduled by default — to run it, add Schedule::command('companies:review --limit=10')->weekly(); to routes/console.php.
 */
class ReviewCompanies extends Command
{
    protected $signature = 'companies:review {--com= : review this company id only (ignores the due rules)} {--mode=auto : auto | full | technical} {--months=1 : review again when the last review is older than N months} {--full-months=3 : a FULL review again when the last full one is older than N months} {--limit=0 : at most this many} {--dry-run : list, do not call the AI}';
    protected $description = 'AI-review (fundamental + technical rating) the companies in Trades: full every 3 months, technical refresh monthly';

    public static function statusKey(int $comId): string { return "company_review:{$comId}"; }

    /**
     * Who is due and how.
     *
     * @return \Illuminate\Support\Collection<int, array{company: Company, mode: string}>
     */
    public static function plan(string $mode = 'auto', int $months = 1, int $fullMonths = 3, int $limit = 0)
    {
        $stale     = now()->subMonths(max(1, $months));
        $fullStale = now()->subMonths(max(1, $fullMonths));
        $out = collect();

        $companies = Company::whereIn('id', DB::table('trades')->select('com_id'))->get()
            ->sortBy([fn ($a, $b) => ($a->ai_reviewed_at !== null) <=> ($b->ai_reviewed_at !== null), fn ($a, $b) => strcmp((string) $a->ai_reviewed_at, (string) $b->ai_reviewed_at), fn ($a, $b) => $a->id <=> $b->id]);

        foreach ($companies as $c) {
            $hasFull   = $c->ai_full_reviewed_at !== null && $c->financial_rating !== null;
            $fullDue   = !$hasFull || $c->ai_full_reviewed_at < $fullStale;
            $anyDue    = $c->ai_reviewed_at === null || $c->ai_reviewed_at < $stale;

            $do = match ($mode) {
                'full'      => $anyDue ? 'full' : null,
                'technical' => ($anyDue && $hasFull) ? 'technical' : null,
                default     => $fullDue ? 'full' : ($anyDue ? 'technical' : null),
            };
            if ($do) $out->push(['company' => $c, 'mode' => $do]);
        }

        return $limit > 0 ? $out->take($limit)->values() : $out->values();
    }

    public function handle(CompanyReviewer $reviewer): int
    {
        $mode = (string) $this->option('mode');
        if (!in_array($mode, ['auto', 'full', 'technical'], true)) { $this->error('--mode must be auto, full or technical'); return self::FAILURE; }

        if ($id = $this->option('com')) {
            $c = Company::find((int) $id);
            if (!$c) { $this->error("No company with id {$id}"); return self::FAILURE; }
            $list = collect([['company' => $c, 'mode' => $mode === 'auto' ? 'full' : $mode]]);
        } else {
            $list = self::plan($mode, (int) $this->option('months'), (int) $this->option('full-months'), (int) $this->option('limit'));
        }

        if ($list->isEmpty()) { $this->info('Nothing is due.'); return self::SUCCESS; }

        if ($this->option('dry-run')) {
            $this->info($list->count() . ' due:');
            foreach ($list as $x) {
                $c = $x['company'];
                $this->line("  {$c->exchange}:{$c->symbol}  [{$x['mode']}]  " . ($c->ai_reviewed_at ? "last review {$c->ai_reviewed_at}, last full " . ($c->ai_full_reviewed_at ?: 'never') : 'never reviewed'));
            }
            return self::SUCCESS;
        }

        if (!CompanyReviewer::keySet()) {
            $msg = 'OPENAI_API_KEY is not set — add it to .env (then `php artisan config:clear` if config is cached)';
            $this->error($msg);
            foreach ($list as $x) Cache::put(self::statusKey($x['company']->id), ['state' => 'error', 'message' => $msg], 600);
            return self::FAILURE;
        }

        $done = 0; $failed = 0; $spent = 0.0;
        foreach ($list as $x) {
            $c = $x['company'];
            $this->line("Reviewing {$c->exchange}:{$c->symbol} ({$x['mode']}) …");
            Cache::put(self::statusKey($c->id), ['state' => 'running', 'started' => time()], 3600);
            try {
                $r = $reviewer->review($c, $this->option('com') ? 'manual' : 'command', $x['mode']);
                $done++; $spent += (float) ($r['cost_usd'] ?? 0);
                Cache::put(self::statusKey($c->id), ['state' => 'done', 'review_id' => $r['id']], 600);
                $this->info("  financial {$r['financial_rating']} · technical {$r['technical_rating']} · overall {$r['overall_rating']} · {$r['verdict']}" . (isset($r['cost_usd']) ? ' · ~$' . $r['cost_usd'] : ''));
            } catch (\Throwable $e) {
                $failed++;
                Cache::put(self::statusKey($c->id), ['state' => 'error', 'message' => $e->getMessage()], 600);
                $this->error('  ' . $e->getMessage());
                // a problem that every company would hit: stop instead of failing the whole list
                if (preg_match('/key|quota|credit|Daily limit|rate limit|reach OpenAI|does not know the model/i', $e->getMessage())) break;
            }
        }

        $this->info("Done: {$done} reviewed, {$failed} failed. Estimated cost ~$" . number_format($spent, 2));
        return $failed && !$done ? self::FAILURE : self::SUCCESS;
    }
}
