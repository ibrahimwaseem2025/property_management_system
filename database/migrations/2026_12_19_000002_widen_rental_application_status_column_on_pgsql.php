<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * H1.5 (regression R1) — `rental_applications.status` is declared
 * `varchar(30)` while the documented vocabulary carries the 33-character
 * status `additional_information_required`
 * (ApplicationStatus::AdditionalInformationRequired). Invisible on SQLite
 * (TEXT ignores the declared width), SQLSTATE 22001 on PostgreSQL the first
 * time the ST-03 loop writes the information-request state.
 * `application_status_history.old_status` / `new_status` carry the same
 * vocabulary and the same defect.
 *
 * Driver-guarded + additive: widens all three columns to varchar(50) on
 * PostgreSQL only — SQLite's untyped TEXT columns are untouched and the
 * migration is a recorded no-op there. No data rewrite is needed: every
 * existing value fits the new width. down() refuses to narrow when live
 * rows already exceed the original 30 characters (the same data-safety
 * stance as the H1.4 conversion migration).
 */
return new class extends Migration
{
    private const WIDEN_FROM = 30;

    private const WIDEN_TO = 50;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return; // SQLite: TEXT has no enforced width — recorded no-op.
        }

        if (Schema::hasTable('rental_applications')) {
            DB::statement(
                'ALTER TABLE rental_applications ALTER COLUMN status TYPE varchar('.self::WIDEN_TO.')'
            );
        }

        if (Schema::hasTable('application_status_history')) {
            DB::statement(
                'ALTER TABLE application_status_history ALTER COLUMN old_status TYPE varchar('.self::WIDEN_TO.')'
            );
            DB::statement(
                'ALTER TABLE application_status_history ALTER COLUMN new_status TYPE varchar('.self::WIDEN_TO.')'
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $overflow = 0;

        if (Schema::hasTable('rental_applications')) {
            $overflow += DB::table('rental_applications')
                ->whereRaw('LENGTH(status) > ?', [self::WIDEN_FROM])->count();
        }

        if (Schema::hasTable('application_status_history')) {
            $overflow += DB::table('application_status_history')
                ->whereRaw('LENGTH(old_status) > ? OR LENGTH(new_status) > ?', [self::WIDEN_FROM, self::WIDEN_FROM])
                ->count();
        }

        if ($overflow > 0) {
            throw new RuntimeException(
                "{$overflow} status value(s) exceed varchar(30); narrowing would truncate live ST-03 data."
            );
        }

        if (Schema::hasTable('rental_applications')) {
            DB::statement(
                'ALTER TABLE rental_applications ALTER COLUMN status TYPE varchar('.self::WIDEN_FROM.')'
            );
        }

        if (Schema::hasTable('application_status_history')) {
            DB::statement(
                'ALTER TABLE application_status_history ALTER COLUMN old_status TYPE varchar('.self::WIDEN_FROM.')'
            );
            DB::statement(
                'ALTER TABLE application_status_history ALTER COLUMN new_status TYPE varchar('.self::WIDEN_FROM.')'
            );
        }
    }
};
