<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business-rule settings for the lease pipeline (kit pattern: additive
 * columns on the app_settings singleton + casts):
 *
 *  - renewal_reminder_days_first / _second — BR-85 (defaults 60 / 30): the
 *    reminder windows before lease end; the dedupe stamp lives on the
 *    lease row (renewal_reminder_sent_at), the windows are policy inputs.
 *
 * Ships together with the R4/R5 settings columns because
 * AppSetting::current() is a SINGLE firstOrCreate contract — the defaults
 * array writes every business-rule key, so the columns must all exist
 * before the first request (documented in the R4 phase log).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('renewal_reminder_days_first')->default(60)->after('viewing_feedback_min_responses');
            $table->unsignedSmallInteger('renewal_reminder_days_second')->default(30)->after('renewal_reminder_days_first');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn(['renewal_reminder_days_first', 'renewal_reminder_days_second']);
        });
    }
};
