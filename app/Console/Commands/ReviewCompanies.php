<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\CompanyReviewer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The AI reviews of the companies you TRACK (the eye toggle in the rows / the popup sets companies.ai_track). Two separate reviews:
 *   TECHNICAL (default)  from our own candles / signals / Fibs, a small model, a few cents each — for every tracked company whose last
 *                        technical review is older than --days (7). This is the weekly job.
 *   FINANCIAL            web research, ~$0.3-0.5 each — MANUAL: only runs when you ask (--mode=financial), for tracked companies with no
 *                        financial review or one older than --months (3). Normally you do it from the popup (button, or Copy prompt / Paste answer).
 *
 *   php artisan companies:review                       weekly technical reviews of everything tracked and due
 *   php artisan companies:review --limit=20 --dry-run  only list who is due
 *   php artisan companies:review --mode=financial      financial reviews of tracked companies that have none / an old one
 *   php artisan companies:review --com=123 --mode=technical   one company, due or not (what the popup's buttons run)
 * Needs OPENAI_API_KEY in .env. Not scheduled by default — add Schedule::command('companies:review')->weeklyOn(6, '10:00'); to routes/console.php to run it every Saturday.
 */
class ReviewCompanies extends Command
{
    protected $signature = 'companies:review {--com= : review this company id only (ignores tracking and the due rules)} {--mode=technical : technical | financial} {--days=7 : technical: review again when the last one is older than N days} {--months=3 : financial: review again when the last one is older than N months} {--limit=0 : at most this many} {--dry-run : list, do not call the AI}';
    protected $description = 'AI technical review (weekly) of the tracked companies; --mode=financial for the manual financial review';

    public static function statusKey(int $comId, string $mode = 'financial'): string { return "company_review:{$comId}:{$mode}"; }

    /** @return \Illuminate\Support\Collection<int, Company> tracked companies due for this kind of review, never-reviewed first then oldest */
    public static function due(string $mode = 'technical', int $days = 7, int $months = 3, int $limit = 0)
    {
        $col   = $mode === 'financial' ? 'ai_financial_reviewed_at' : 'ai_tech_reviewed_at';
        // By calendar DATE, not by clock time: reviewed today -> never again today; reviewed on the same weekday last week -> due now (a plain
        // "older than 7 x 24h" would skip a company reviewed a few minutes after this weekly run for a whole extra week).
        $stale = $mode === 'financial' ? today()->subMonths(max(1, $months))->addDay() : today()->subDays(max(1, $days) - 1);

        $q = Company::where('ai_track', 1)->where(fn ($w) => $w->whereNull($col)->orWhere($col, '<', $stale))
            ->orderByRaw("{$col} IS NOT NULL")->orderBy($col)->orderBy('id');
        if ($limit > 0) $q->limit($limit);
        return $q->get();
    }

    public function handle(CompanyReviewer $reviewer): int
    {
        $mode = (string) $this->option('mode');
        if (!in_array($mode, ['technical', 'financial'], true)) { $this->error('--mode must be technical or financial'); return self::FAILURE; }

        if ($id = $this->option('com')) {
            $c = Company::find((int) $id);
            if (!$c) { $this->error("No company with id {$id}"); return self::FAILURE; }
            $list = collect([$c]);
        } else {
            $list = self::due($mode, (int) $this->option('days'), (int) $this->option('months'), (int) $this->option('limit'));
        }

        if ($list->isEmpty()) { $this->info("Nothing is due — no tracked company needs a {$mode} review."); return self::SUCCESS; }

        $col = $mode === 'financial' ? 'ai_financial_reviewed_at' : 'ai_tech_reviewed_at';
        if ($this->option('dry-run')) {
            $this->info($list->count() . " tracked compan" . ($list->count() === 1 ? 'y' : 'ies') . " due for a {$mode} review:");
            foreach ($list as $c) $this->line("  {$c->exchange}:{$c->symbol}  " . ($c->$col ? "last {$mode} review {$c->$col}" : "never reviewed ({$mode})"));
            return self::SUCCESS;
        }

        if (!CompanyReviewer::keySet()) {
            $msg = 'OPENAI_API_KEY is not set — add it to .env (then `php artisan config:clear` if config is cached)';
            $this->error($msg);
            foreach ($list as $c) Cache::put(self::statusKey($c->id, $mode), ['state' => 'error', 'message' => $msg], 600);
            return self::FAILURE;
        }

        $done = 0; $failed = 0; $spent = 0.0;
        foreach ($list as $c) {
            $this->line("Reviewing {$c->exchange}:{$c->symbol} ({$mode}) …");
            Cache::put(self::statusKey($c->id, $mode), ['state' => 'running', 'started' => time()], 3600);
            try {
                $r = $reviewer->review($c, $this->option('com') ? 'manual' : 'command', $mode);
                $done++; $spent += (float) ($r['cost_usd'] ?? 0);
                Cache::put(self::statusKey($c->id, $mode), ['state' => 'done', 'review_id' => $r['id']], 600);
                $this->info("  financial {$r['financial_rating']} · technical {$r['technical_rating']} · overall {$r['overall_rating']}" . (isset($r['cost_usd']) ? ' · ~$' . $r['cost_usd'] : ''));
            } catch (\Throwable $e) {
                $failed++;
                Cache::put(self::statusKey($c->id, $mode), ['state' => 'error', 'message' => $e->getMessage()], 600);
                $this->error('  ' . $e->getMessage());
                // a problem that every company would hit: stop instead of failing the whole list
                if (preg_match('/key|quota|credit|Daily limit|rate limit|reach OpenAI|does not know the model/i', $e->getMessage())) break;
            }
        }

        $this->info("Done: {$done} reviewed, {$failed} failed. Estimated cost ~$" . number_format($spent, 2));
        return $failed && !$done ? self::FAILURE : self::SUCCESS;
    }
}
