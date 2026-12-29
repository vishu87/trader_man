<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\IpoListingDates;

class FillIpoListingDates extends Command
{
    protected $signature = 'ipos:fill-listing-dates {--dry-run : show what would be filled, change nothing}';

    protected $description = "Set the IPO watchlist listing dates from the stored candles (a first candle within the last year = the listing day). The candle sync does this by itself; this is the manual backfill";

    public function handle(): int
    {
        $r = IpoListingDates::run(!$this->option('dry-run'), fn ($line) => $this->line($line));

        $this->info($r['checked'] . ' IPO stocks checked: ' . count($r['filled']) . ' empty date(s) ' . ($r['applied'] ? 'filled' : 'would be filled') . ', ' . count($r['fixed']) . ' ' . ($r['applied'] ? 'corrected' : 'would be corrected') . ', ' . count($r['waiting']) . ' without candles yet');

        return self::SUCCESS;
    }
}
