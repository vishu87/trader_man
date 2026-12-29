<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Companies refactor, PHASE 1 (additive only — nothing is dropped, old columns keep working).
 *
 *  - creates `companies`: ONE ROW PER EXCHANGE LISTING (unique exchange+symbol) and the single home of
 *    zerodha_symbol, instrument_token, name, isin, listing_date and the yellow-candle flags
 *  - backfills it from every table that carries a symbol (holdings first, so their zerodha_symbol / token win)
 *  - adds a nullable `com_id` to every symbol table and backfills it
 *
 * Phase 2 switches the code to com_id; Phase 3 (2026_12_31_000002) drops the old columns.
 * Old scanner tables (scanner_*) are intentionally untouched.
 */
return new class extends Migration
{
    /** tables with exchange + symbol columns */
    private array $withExchange = [
        'chart_views', 'live_positions', 'live_signal_duplicates', 'live_signals', 'paper_trades',
        'portfolio_adjustments', 'stock_candle_sync', 'stock_candles', 'symbol_fib_levels', 'symbol_fibs',
        'trade_signals', 'trades', 'zerodha_trades',
    ];

    /** tables with a symbol column but no exchange (NSE assumed, falls back to any exchange) */
    private array $symbolOnly = ['live_orders', 'portfolio_removals'];

    public function up(): void
    {
        DB::unprepared("
            CREATE TABLE IF NOT EXISTS `companies` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `exchange` VARCHAR(10) NOT NULL DEFAULT 'NSE',
              `symbol` VARCHAR(50) NOT NULL,
              `zerodha_symbol` VARCHAR(50) NULL DEFAULT NULL,
              `instrument_token` BIGINT NULL DEFAULT NULL,
              `name` VARCHAR(150) NULL DEFAULT NULL,
              `isin` VARCHAR(20) NULL DEFAULT NULL,
              `listing_date` DATE NULL DEFAULT NULL,
              `yellow_weekly` TINYINT NOT NULL DEFAULT 0,
              `yellow_monthly` TINYINT NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP NULL DEFAULT NULL,
              `updated_at` TIMESTAMP NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_companies_exchange_symbol` (`exchange`, `symbol`),
              KEY `zerodha_symbol` (`exchange`, `zerodha_symbol`),
              KEY `instrument_token` (`instrument_token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 1. holdings first (they carry the zerodha symbol + token)
        DB::unprepared("
            INSERT IGNORE INTO companies (exchange, symbol, zerodha_symbol, instrument_token, created_at, updated_at)
            SELECT exchange, symbol, MAX(NULLIF(zerodha_symbol, '')), MAX(instrument_token), NOW(), NOW()
            FROM portfolio_holdings GROUP BY exchange, symbol
        ");

        // 2. watchlist items (names, tokens, listing dates, yellow flags) — new companies, then fill blanks on existing ones
        DB::unprepared("
            INSERT IGNORE INTO companies (exchange, symbol, created_at, updated_at)
            SELECT w.exchange, w.symbol, NOW(), NOW()
            FROM (SELECT DISTINCT exchange, symbol FROM watchlist_items) w
            LEFT JOIN companies c ON c.exchange = w.exchange AND (c.symbol = w.symbol OR c.zerodha_symbol = w.symbol)
            WHERE c.id IS NULL
        ");
        DB::unprepared("
            UPDATE companies c
            JOIN (SELECT exchange, symbol, MAX(NULLIF(name, '')) AS name, MAX(instrument_token) AS token,
                         MAX(listing_date) AS listing_date, MAX(yellow_weekly) AS yw, MAX(yellow_monthly) AS ym
                  FROM watchlist_items GROUP BY exchange, symbol) w
              ON w.exchange = c.exchange AND (w.symbol = c.symbol OR w.symbol = c.zerodha_symbol)
            SET c.name = COALESCE(c.name, w.name),
                c.instrument_token = COALESCE(c.instrument_token, w.token),
                c.listing_date = COALESCE(c.listing_date, w.listing_date),
                c.yellow_weekly = GREATEST(c.yellow_weekly, w.yw),
                c.yellow_monthly = GREATEST(c.yellow_monthly, w.ym)
        ");

        // 3. every other table: add the companies that are still missing
        foreach ($this->withExchange as $t) {
            DB::unprepared("
                INSERT IGNORE INTO companies (exchange, symbol, created_at, updated_at)
                SELECT s.exchange, s.symbol, NOW(), NOW()
                FROM (SELECT DISTINCT exchange, symbol FROM `$t`) s
                LEFT JOIN companies c ON c.exchange = s.exchange AND (c.symbol = s.symbol OR c.zerodha_symbol = s.symbol)
                WHERE c.id IS NULL
            ");
        }
        foreach ($this->symbolOnly as $t) {
            DB::unprepared("
                INSERT IGNORE INTO companies (exchange, symbol, created_at, updated_at)
                SELECT 'NSE', s.symbol, NOW(), NOW()
                FROM (SELECT DISTINCT symbol FROM `$t`) s
                LEFT JOIN companies c ON (c.symbol = s.symbol OR c.zerodha_symbol = s.symbol)
                WHERE c.id IS NULL
            ");
        }

        // zerodha_symbol defaults to the symbol; ISIN comes from the tradebook
        DB::unprepared("UPDATE companies SET zerodha_symbol = symbol WHERE zerodha_symbol IS NULL OR zerodha_symbol = ''");
        DB::unprepared("
            UPDATE companies c
            JOIN (SELECT exchange, symbol, MAX(isin) AS isin FROM zerodha_trades WHERE isin IS NOT NULL AND isin <> '' GROUP BY exchange, symbol) z
              ON z.exchange = c.exchange AND (z.symbol = c.symbol OR z.symbol = c.zerodha_symbol)
            SET c.isin = z.isin WHERE c.isin IS NULL
        ");

        // 4. com_id on every table, backfilled (exact symbol first, then zerodha symbol)
        foreach (array_merge($this->withExchange, ['watchlist_items', 'portfolio_holdings']) as $t) {
            DB::unprepared("ALTER TABLE `$t` ADD `com_id` INT NULL DEFAULT NULL");
            DB::unprepared("UPDATE `$t` t JOIN companies c ON c.exchange = t.exchange AND c.symbol = t.symbol SET t.com_id = c.id");
            DB::unprepared("UPDATE `$t` t JOIN companies c ON c.exchange = t.exchange AND c.zerodha_symbol = t.symbol SET t.com_id = c.id WHERE t.com_id IS NULL");
        }
        foreach ($this->symbolOnly as $t) {
            DB::unprepared("ALTER TABLE `$t` ADD `com_id` INT NULL DEFAULT NULL");
            DB::unprepared("UPDATE `$t` t JOIN companies c ON c.exchange = 'NSE' AND c.symbol = t.symbol SET t.com_id = c.id");
            DB::unprepared("UPDATE `$t` t JOIN companies c ON c.exchange = 'NSE' AND c.zerodha_symbol = t.symbol SET t.com_id = c.id WHERE t.com_id IS NULL");
            DB::unprepared("UPDATE `$t` t JOIN companies c ON c.symbol = t.symbol SET t.com_id = c.id WHERE t.com_id IS NULL");
        }

        // lookup indexes (the unique keys on com_id come with the Phase 3 clean-up)
        foreach (array_merge($this->withExchange, ['watchlist_items', 'portfolio_holdings'], $this->symbolOnly) as $t) {
            if ($t === 'stock_candles') {
                DB::unprepared("ALTER TABLE `stock_candles` ADD INDEX `idx_stock_candles_com` (`com_id`, `timeframe`, `date`)");
            } else {
                DB::unprepared("ALTER TABLE `$t` ADD INDEX `idx_{$t}_com` (`com_id`)");
            }
        }
    }

    public function down(): void
    {
        foreach (array_merge($this->withExchange, ['watchlist_items', 'portfolio_holdings'], $this->symbolOnly) as $t) {
            DB::unprepared("ALTER TABLE `$t` DROP COLUMN `com_id`");
        }
        DB::unprepared('DROP TABLE IF EXISTS `companies`');
    }
};
