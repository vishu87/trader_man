<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// The Kite access token: every hour, fetch it from the token link and store it in app_settings if it differs from the one stored.
// The python scripts and every Kite call read it from there. Needs the scheduler cron (* * * * * php artisan schedule:run).
Schedule::command('kite:refresh-token')->hourly()->withoutOverlapping();

// Daily + weekly candles for the portfolio and watchlists, after the market closes (needs the scheduler cron)
Schedule::command('candles:sync')->weekdays()->at('16:30');

// (The IPO watchlist's listing dates are set by the candle sync itself: a stock whose first candle is within the last year was listed that day.
//  `php artisan ipos:fill-listing-dates` is the manual backfill from candles already stored.)

// Today's Zerodha executions, shortly after the market closes (Kite only returns the current day, so a missed day can only be
// filled from an uploaded tradebook). Needs the scheduler cron and today's Kite token.
Schedule::command('zerodha:sync-trades')->weekdays()->at('15:45')->withoutOverlapping();

// Live trading: every minute while the market is open — act on waiting signals, update orders, stop / target / time exits.
// Needs the scheduler cron (* * * * * php artisan schedule:run). Exits keep running even when trading is switched off.
Schedule::command('live:tick')->weekdays()->everyMinute()->between('9:10', '15:40')->withoutOverlapping(10);

// Recently LISTED IPOs from Screener (newest 2 pages) into the IPO watchlist, after the candle sync. Upcoming IPOs wait until they list;
// the candle sync then sets each one's listing date from its first candle.
Schedule::command('ipos:fetch')->dailyAt('18:30')->withoutOverlapping();

// AI technical review (rating out of 10, from our own candles / ChartInk signals / Fibs) of every company with the eye toggle on: weekly, Saturday
// morning, after Friday's candle sync. Only companies whose last technical review is over 7 days old; a few cents each. The FINANCIAL review is manual
// (popup) and is not scheduled. Needs OPENAI_API_KEY and the scheduler cron.
Schedule::command('companies:review')->weeklyOn(6, '10:00')->withoutOverlapping();
