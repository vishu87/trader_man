<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\IpoFetcher;

class FetchIpos extends Command
{
    protected $signature = 'ipos:fetch {--pages= : how many of the newest pages to fetch (default 2)} {--dry-run : show what would be added / removed, change nothing}';

    protected $description = "Add the recently LISTED mainboard IPOs from Screener to the IPO watchlist (newest 2 pages); SME issues are never added and are removed if present";

    public function handle(): int
    {
        $result = IpoFetcher::run($this->option('pages') ? (int) $this->option('pages') : null, fn ($line) => $this->line($line), \App\Services\IpoFetcher::DELAY_SECONDS, (bool) $this->option('dry-run'));

        $result['success'] ? $this->info($result['message']) : $this->error($result['message']);

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
