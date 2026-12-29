<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The log of Zerodha orders applied to a portfolio bucket: what the holding was before and after, so every adjustment can be seen and undone
        DB::unprepared("
            CREATE TABLE `portfolio_adjustments` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `order_key` VARCHAR(150) NOT NULL,
              `exchange` VARCHAR(10) NOT NULL,
              `symbol` VARCHAR(50) NOT NULL,
              `side` VARCHAR(4) NOT NULL,
              `trade_date` DATE NOT NULL,
              `quantity` INT NOT NULL,
              `price` DECIMAL(14,4) NOT NULL,
              `bucket_id` INT NOT NULL,
              `bucket_name` VARCHAR(100) NOT NULL,
              `holding_id` INT NULL DEFAULT NULL,
              `before_qty` INT NOT NULL DEFAULT 0,
              `before_avg` DECIMAL(14,4) NOT NULL DEFAULT 0,
              `after_qty` INT NOT NULL DEFAULT 0,
              `after_avg` DECIMAL(14,4) NOT NULL DEFAULT 0,
              `holding_created` TINYINT(1) NOT NULL DEFAULT 0,
              `holding_removed` TINYINT(1) NOT NULL DEFAULT 0,
              `holding_snapshot` TEXT NULL,
              `created_at` DATETIME NOT NULL,
              `undone_at` DATETIME NULL DEFAULT NULL,
              PRIMARY KEY (`id`),
              INDEX (`order_key`),
              INDEX (`bucket_id`, `symbol`)
            ) ENGINE=InnoDB;
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS `portfolio_adjustments`');
    }
};
