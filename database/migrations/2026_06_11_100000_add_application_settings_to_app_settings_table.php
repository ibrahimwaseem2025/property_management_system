<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business-rule settings for the acquisition and lease pipelines (kit
 * pattern: additive columns on the app_settings singleton + casts):
 *
 *  - max_open_applications_per_client — BR-32 (UD-07, default 5): the cap
 *    on simultaneous OPEN applications per client.
 *  - min_lease_term_months / max_lease_term_months — BR-53's term bounds
 *    (proposed 1–120). Owned here because the APPLICATION validation runs
 *    first (roadmap R4: `requested_duration_months` within settings
 *    bounds); the R6 lease service reads the same bounds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('max_open_applications_per_client')->default(5)->after('chat_max_upload_bytes');
            $table->unsignedSmallInteger('min_lease_term_months')->default(1)->after('max_open_applications_per_client');
            $table->unsignedSmallInteger('max_lease_term_months')->default(120)->after('min_lease_term_months');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn(['max_open_applications_per_client', 'min_lease_term_months', 'max_lease_term_months']);
        });
    }
};
