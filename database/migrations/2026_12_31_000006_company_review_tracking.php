<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial and technical reviews are tracked separately:
 *   ai_financial_reviewed_at  (was ai_full_reviewed_at)  last financial review
 *   ai_tech_reviewed_at                                   last technical review
 *   ai_reviewed_at                                        last review of either kind
 *   ai_track                                              1 = the weekly technical review (php artisan companies:review) includes this company
 * Companies already in Trades start with tracking on. Old 'full' review rows stay as they are (they hold both a financial and a technical rating).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'ai_full_reviewed_at') && !Schema::hasColumn('companies', 'ai_financial_reviewed_at')) {
            Schema::table('companies', fn (Blueprint $t) => $t->renameColumn('ai_full_reviewed_at', 'ai_financial_reviewed_at'));
        }
        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'ai_tech_reviewed_at')) $t->dateTime('ai_tech_reviewed_at')->nullable()->after('ai_financial_reviewed_at');
            if (!Schema::hasColumn('companies', 'ai_track'))            $t->boolean('ai_track')->default(false)->index();
        });

        // an old full review rated both sides
        DB::table('companies')->whereNotNull('technical_rating')->whereNotNull('ai_financial_reviewed_at')->whereNull('ai_tech_reviewed_at')
            ->update(['ai_tech_reviewed_at' => DB::raw('ai_financial_reviewed_at')]);
        DB::table('companies')->whereIn('id', DB::table('trades')->select('com_id'))->update(['ai_track' => 1]);
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['ai_tech_reviewed_at', 'ai_track']));
        Schema::table('companies', fn (Blueprint $t) => $t->renameColumn('ai_financial_reviewed_at', 'ai_full_reviewed_at'));
    }
};
