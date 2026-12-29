<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Trades are grouped in buckets instead of being active / archived.
 * Existing trades: the ones that were active go to a "Default" bucket, the archived ones to an "Archived" bucket (only created if any exist).
 * Then trades.status and trades.archived_at are dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('trade_buckets')) {
            Schema::create('trade_buckets', function (Blueprint $t) {
                $t->increments('id');
                $t->string('name', 80)->unique();
                $t->unsignedInteger('sort_order')->default(0);
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
            });
        }

        if (!Schema::hasColumn('trades', 'bucket_id')) {
            Schema::table('trades', function (Blueprint $t) {
                $t->unsignedInteger('bucket_id')->nullable()->after('com_id')->index();
            });
        }

        $now = now();
        $defaultId = DB::table('trade_buckets')->where('name', 'Default')->value('id')
            ?? DB::table('trade_buckets')->insertGetId(['name' => 'Default', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);

        if (Schema::hasColumn('trades', 'status')) {
            if (DB::table('trades')->where('status', 'archived')->exists()) {
                $archivedId = DB::table('trade_buckets')->where('name', 'Archived')->value('id')
                    ?? DB::table('trade_buckets')->insertGetId(['name' => 'Archived', 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('trades')->where('status', 'archived')->whereNull('bucket_id')->update(['bucket_id' => $archivedId]);
            }
        }
        DB::table('trades')->whereNull('bucket_id')->update(['bucket_id' => $defaultId]);

        // (dropping a column drops its single-column index with it)
        foreach (['status', 'archived_at'] as $col) {
            if (Schema::hasColumn('trades', $col)) Schema::table('trades', fn (Blueprint $t) => $t->dropColumn($col));
        }

        Schema::table('trades', function (Blueprint $t) {
            $t->unsignedInteger('bucket_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('trades', function (Blueprint $t) {
            $t->string('status', 8)->default('active')->after('bucket_id');
            $t->dateTime('archived_at')->nullable();
        });
        Schema::table('trades', fn (Blueprint $t) => $t->dropColumn('bucket_id'));
        Schema::dropIfExists('trade_buckets');
    }
};
