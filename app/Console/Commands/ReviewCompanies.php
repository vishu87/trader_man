<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\CompanyReviewer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * AI-review the companies that are in the Trades table (any bucket) and have not been reviewed in the last month.
 *   php artisan companies:review                 all that are due
 *   php artisan companies:review --limit=5       at most 5 (never-reviewed first, then the oldest review)
 *   php artisan companies:review --dry-run       only list who is due
 *   php artisan companies:review --com=123       one company, due or not (this is what the popup's Review button runs)
 * Needs OPENAI_API_KEY in .env. Not scheduled by default — to run it, add Schedule::command('companies:review --limit=10')->weekly(); to routes/console.php.
 */
class ReviewCompanies extends Command
{
    protected $signature = 'companies:review {--com= : review this company id only (ignores the one-month rule)} {--months=1 : "not reviewed in the last N months"} {--limit=0 : at most this many} {--dry-run : list, do not call the AI}';
    protected $description = 'AI-review (fundamental + technical rating) the companies in Trades that were not reviewed in the last month';

    public static function statusKey(int $comId): string { return "company_review:{$comId}"; }

    /** @return \Illuminate\Support\Collection<int, Company> */
    public static function due(int $months = 1, int $limit = 0)
    {
        $q = Company::whereIn('id', DB::table('trades')->select('com_id'))
            ->where(fn ($w) => $w->whereNull('ai_reviewed_at')->orWhere('ai_reviewed_at', '<', now()->subMonths(max(1, $months))))
            ->orderByRaw('ai_reviewed_at IS NOT NULL')->orderBy('ai_reviewed_at')->orderBy('id');
        if ($limit > 0) $q->limit($limit);
        return $q->get();
    }

    public function handle(CompanyReviewer $reviewer): int
    {
        if ($id = $this->option('com')) {
            $c = Company::find((int) $id);
            if (!$c) { $this->error("No company with id {$id}"); return self::FAILURE; }
            $list = collect([$c]);
        } else {
            $list = self::due((int) $this->option('months'), (int) $this->option('limit'));
        }

        if ($list->isEmpty()) { $this->info('Nothing is due — every company in Trades has a review from the last month.'); return self::SUCCESS; }

        if ($this->option('dry-run')) {
            $this->info($list->count() . ' compan' . ($list->count() === 1 ? 'y is' : 'ies are') . ' due:');
            foreach ($list as $c) $this->line("  {$c->exchange}:{$c->symbol}  " . ($c->ai_reviewed_at ? 'last reviewed ' . $c->ai_reviewed_at : 'never reviewed'));
            return self::SUCCESS;
        }

        if (!CompanyReviewer::keySet()) {
            $msg = 'OPENAI_API_KEY is not set — add it to .env (then `php artisan config:clear` if config is cached)';
            $this->error($msg);
            foreach ($list as $c) Cache::put(self::statusKey($c->id), ['state' => 'error', 'message' => $msg], 600);
            return self::FAILURE;
        }

        $done = 0; $failed = 0;
        foreach ($list as $c) {
            $this->line("Reviewing {$c->exchange}:{$c->symbol} …");
            Cache::put(self::statusKey($c->id), ['state' => 'running', 'started' => time()], 3600);
            try {
                $r = $reviewer->review($c, $this->option('com') ? 'manual' : 'command');
                $done++;
                Cache::put(self::statusKey($c->id), ['state' => 'done', 'review_id' => $r['id']], 600);
                $this->info("  financial {$r['financial_rating']} · technical {$r['technical_rating']} · overall {$r['overall_rating']} · {$r['verdict']}");
            } catch (\Throwable $e) {
                $failed++;
                Cache::put(self::statusKey($c->id), ['state' => 'error', 'message' => $e->getMessage()], 600);
                $this->error('  ' . $e->getMessage());
                // a problem that every company would hit: stop instead of failing the whole list
                if (preg_match('/key|quota|credit|Daily limit|rate limit|reach OpenAI/i', $e->getMessage())) break;
            }
        }

        $this->info("Done: {$done} reviewed, {$failed} failed.");
        return $failed && !$done ? self::FAILURE : self::SUCCESS;
    }
}
