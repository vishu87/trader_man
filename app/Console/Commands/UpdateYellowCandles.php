<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\YellowCandles;

class UpdateYellowCandles extends Command
{
    protected $signature = 'candles:yellow {--dry-run : only count, change nothing}';

    protected $description = 'Set the watchlist "yellow candle" flags (weekly / monthly) from the stored candles. The candle sync does this by itself; this is the manual backfill';

    public function handle(): int
    {
        $r = YellowCandles::run(!$this->option('dry-run'));
        $this->info("{$r['symbols']} watchlist symbols: {$r['yellow_weekly']} yellow on the weekly chart, {$r['yellow_monthly']} on the monthly; {$r['changed']} " . ($this->option('dry-run') ? 'would change' : 'updated'));
        return self::SUCCESS;
    }
}
