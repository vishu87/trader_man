<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // "Yellow candle" = the chart's yellow volume bar: an UP candle whose volume is more than 3x its 21-period volume average.
        // 0 = neither of the last two candles is yellow, 1 = the previous candle was, 2 = the current (latest) candle is. Set by the candle sync.
        DB::unprepared("
            ALTER TABLE `watchlist_items`
              ADD `yellow_weekly`  TINYINT NOT NULL DEFAULT 0,
              ADD `yellow_monthly` TINYINT NOT NULL DEFAULT 0
        ");
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE `watchlist_items` DROP COLUMN `yellow_weekly`, DROP COLUMN `yellow_monthly`');
    }
};
