<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\IpoFetcher;

class FetchIpos extends Command
{
    protected $signature = 'ipos:fetch {--pages= : how many of the newest pages to fetch (default 2)}';

    protected $description = "Add the recently LISTED IPOs from Screener to the 'IPO' watchlist (newest 2 pages; upcoming ones wait until they list)";

    public function handle(): int
    {
        $result = IpoFetcher::run($this->option('pages') ? (int) $this->option('pages') : null, fn ($line) => $this->line($line));

        $result['success'] ? $this->info($result['message']) : $this->error($result['message']);

        return $result['success'] ? self::SUCCESS : self::FAILURE;
    }
}
