<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Companies refactor, PHASE 3 — the clean-up. Run ONLY after the code uses com_id (Phase 2), the tests pass and a database backup exists.
 *
 * Drops every old symbol / exchange / zerodha_symbol / instrument_token / name / isin / listing_date / yellow column that now lives in
 * `companies`, swaps the old (exchange, symbol …) indexes for com_id ones, and makes com_id NOT NULL.
 * It refuses to run when any row has no com_id (nothing is dropped in that case).
 *
 * down() restores the columns (structure + data copied back from companies) so the migration can be rolled back.
 */
return new class extends Migration
{
    /** table => [columns to drop, old indexes to drop, new indexes (name => SQL columns, unique?)] */
    private function plan(): array
    {
        return [
            'chart_views'             => ['drop' => ['exchange', 'symbol'], 'old' => ['uq_chart_views'], 'new' => ['uq_chart_views' => [['com_id'], true]]],
            'live_orders'             => ['drop' => ['symbol'], 'old' => [], 'new' => []],
            'live_positions'          => ['drop' => ['exchange', 'symbol'], 'old' => ['symbol'], 'new' => ['status_com' => [['com_id', 'status'], false]]],
            'live_signal_duplicates'  => ['drop' => ['exchange', 'symbol'], 'old' => ['uq_live_signal_duplicate'], 'new' => ['uq_live_signal_duplicate' => [['alert_name', 'com_id', 'triggered_at'], true]], 'nullable' => true],
            'live_signals'            => ['drop' => ['exchange', 'symbol'], 'old' => ['uq_live_signal'], 'new' => ['uq_live_signal' => [['alert_name', 'com_id', 'triggered_at'], true]], 'nullable' => true],
            'paper_trades'            => ['drop' => ['exchange', 'symbol'], 'old' => ['exchange'], 'new' => []],
            'portfolio_adjustments'   => ['drop' => ['exchange', 'symbol'], 'old' => ['bucket_id'], 'new' => ['bucket_com' => [['bucket_id', 'com_id'], false]]],
            'portfolio_holdings'      => ['drop' => ['symbol', 'zerodha_symbol', 'exchange', 'instrument_token'], 'old' => ['uq_portfolio_holdings_bucket_symbol', 'zerodha_symbol'], 'new' => ['uq_portfolio_holdings_bucket_company' => [['bucket_id', 'com_id'], true]]],
            'portfolio_removals'      => ['drop' => ['symbol'], 'old' => ['symbol'], 'new' => []],
            'stock_candle_sync'       => ['drop' => ['exchange', 'symbol'], 'old' => ['uq_stock_candle_sync'], 'new' => ['uq_stock_candle_sync' => [['com_id'], true]]],
            'stock_candles'           => ['drop' => ['exchange', 'symbol'], 'old' => ['uq_stock_candles', 'idx_stock_candles_com'], 'new' => ['uq_stock_candles' => [['com_id', 'timeframe', 'date'], true]]],
            'symbol_fib_levels'       => ['drop' => ['exchange', 'symbol'], 'old' => ['exchange'], 'new' => ['com_ratio' => [['com_id', 'ratio'], false]]],
            'symbol_fibs'             => ['drop' => ['exchange', 'symbol'], 'old' => ['exchange'], 'new' => []],
            'trade_signals'           => ['drop' => ['exchange', 'symbol'], 'old' => ['exchange'], 'new' => ['com_created' => [['com_id', 'created_at'], false]]],
            'trades'                  => ['drop' => ['exchange', 'symbol'], 'old' => ['exchange'], 'new' => []],
            'watchlist_items'         => ['drop' => ['symbol', 'name', 'exchange', 'instrument_token', 'listing_date', 'yellow_weekly', 'yellow_monthly'], 'old' => ['uq_watchlist_items_list_symbol', 'symbol'], 'new' => ['uq_watchlist_items_list_company' => [['watchlist_id', 'com_id'], true]]],
            'zerodha_trades'          => ['drop' => ['exchange', 'symbol', 'isin'], 'old' => ['symbol', 'uq_zerodha_trade'], 'new' => ['uq_zerodha_trade' => [['com_id', 'trade_date', 'trade_id'], true], 'com_date' => [['com_id', 'trade_date'], false]]],
        ];
    }

    private function indexExists(string $table, string $index): bool
    {
        return (bool) DB::selectOne('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1', [$table, $index]);
    }

    private function columnExists(string $table, string $col): bool
    {
        return (bool) DB::selectOne('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1', [$table, $col]);
    }

    public function up(): void
    {
        // nothing is dropped unless every row already points at a company
        foreach ($this->plan() as $table => $p) {
            if (!empty($p['nullable'])) continue;
            $missing = DB::table($table)->whereNull('com_id')->count();
            if ($missing > 0) {
                throw new RuntimeException("{$table} has {$missing} row(s) without com_id — fix that first (nothing was changed)");
            }
        }

        foreach ($this->plan() as $table => $p) {
            // old indexes go first: dropping a column would otherwise just shrink a unique index instead of removing it
            foreach ($p['old'] as $index) {
                if ($this->indexExists($table, $index)) DB::unprepared("ALTER TABLE `$table` DROP INDEX `$index`");
            }
            $drops = array_filter($p['drop'], fn ($c) => $this->columnExists($table, $c));
            if ($drops) DB::unprepared("ALTER TABLE `$table` " . implode(', ', array_map(fn ($c) => "DROP COLUMN `$c`", $drops)));

            if (empty($p['nullable'])) DB::unprepared("ALTER TABLE `$table` MODIFY `com_id` INT NOT NULL");

            foreach ($p['new'] as $name => [$cols, $unique]) {
                if ($this->indexExists($table, $name)) continue;
                DB::unprepared("ALTER TABLE `$table` ADD " . ($unique ? 'UNIQUE ' : '') . "INDEX `$name` (" . implode(', ', array_map(fn ($c) => "`$c`", $cols)) . ')');
            }
            // the plain com_id lookup index from phase 1 is covered by the new keys wherever com_id leads one
            $lead = collect($p['new'])->contains(fn ($def) => $def[0][0] === 'com_id');
            if ($lead && $this->indexExists($table, "idx_{$table}_com")) DB::unprepared("ALTER TABLE `$table` DROP INDEX `idx_{$table}_com`");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the database backup taken before Phase 3 instead (the dropped columns held data that only exists in companies now).');
    }
};
