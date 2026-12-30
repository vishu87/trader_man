<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two kinds of AI review: 'full' (web research + everything, expensive, quarterly) and 'technical' (our own data only, cheap, monthly).
 * Existing reviews are all full ones. Each review also records the web searches it used and its estimated cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_reviews', function (Blueprint $t) {
            if (!Schema::hasColumn('company_reviews', 'kind'))        $t->string('kind', 10)->default('full')->after('com_id');
            if (!Schema::hasColumn('company_reviews', 'search_calls')) $t->unsignedSmallInteger('search_calls')->default(0);
            if (!Schema::hasColumn('company_reviews', 'cost_usd'))    $t->decimal('cost_usd', 8, 4)->nullable();
        });

        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'ai_full_reviewed_at')) $t->dateTime('ai_full_reviewed_at')->nullable()->after('ai_reviewed_at');
        });

        DB::table('companies')->whereNotNull('ai_reviewed_at')->whereNull('ai_full_reviewed_at')->update(['ai_full_reviewed_at' => DB::raw('ai_reviewed_at')]);
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('ai_full_reviewed_at'));
        Schema::table('company_reviews', fn (Blueprint $t) => $t->dropColumn(['kind', 'search_calls', 'cost_usd']));
    }
};
