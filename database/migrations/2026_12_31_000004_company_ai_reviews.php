<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** AI research on a company: the latest ratings live on companies, every full report is kept in company_reviews. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            if (!Schema::hasColumn('companies', 'sector'))           $t->string('sector', 120)->nullable()->after('name');
            if (!Schema::hasColumn('companies', 'industry'))         $t->string('industry', 120)->nullable()->after('sector');
            if (!Schema::hasColumn('companies', 'financial_rating')) $t->decimal('financial_rating', 3, 1)->nullable();
            if (!Schema::hasColumn('companies', 'technical_rating')) $t->decimal('technical_rating', 3, 1)->nullable();
            if (!Schema::hasColumn('companies', 'overall_rating'))   $t->decimal('overall_rating', 3, 1)->nullable();
            if (!Schema::hasColumn('companies', 'ai_verdict'))       $t->string('ai_verdict', 40)->nullable();
            if (!Schema::hasColumn('companies', 'ai_reviewed_at'))   $t->dateTime('ai_reviewed_at')->nullable();
        });

        if (!Schema::hasTable('company_reviews')) {
            Schema::create('company_reviews', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('com_id')->index();
                $t->decimal('financial_rating', 3, 1)->nullable();
                $t->decimal('technical_rating', 3, 1)->nullable();
                $t->decimal('overall_rating', 3, 1)->nullable();
                $t->string('verdict', 40)->nullable();
                $t->string('data_confidence', 20)->nullable();
                $t->longText('report');                       // the full structured JSON
                $t->string('model', 60)->nullable();
                $t->unsignedInteger('input_tokens')->default(0);
                $t->unsignedInteger('output_tokens')->default(0);
                $t->string('source', 12)->default('manual');   // manual | command
                $t->dateTime('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_reviews');
        Schema::table('companies', function (Blueprint $t) {
            $t->dropColumn(['sector', 'industry', 'financial_rating', 'technical_rating', 'overall_rating', 'ai_verdict', 'ai_reviewed_at']);
        });
    }
};
