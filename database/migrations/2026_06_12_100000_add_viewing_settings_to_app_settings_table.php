<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business-rule settings for the viewing pipeline (kit pattern: additive
 * columns on the app_settings singleton + casts):
 *
 *  - viewing_feedback_min_responses — BR-46 / UD-17 (default 3): the
 *    anonymity threshold under which owner-facing reason percentages are
 *    withheld.
 *
 * Ships together with the R4/R6 settings columns because
 * AppSetting::current() is a SINGLE firstOrCreate contract — the defaults
 * array writes every business-rule key, so the columns must all exist
 * before the first request (documented in the R4 phase log).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('viewing_feedback_min_responses')->default(3)->after('max_lease_term_months');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn('viewing_feedback_min_responses');
        });
    }
};
