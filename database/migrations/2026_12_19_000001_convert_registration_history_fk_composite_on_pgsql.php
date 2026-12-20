<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * H1.4 — the LAST R9-D1 exception edge (`property_registration_history →
 * property_registrations`) becomes a composite workspace-safe FK on
 * PostgreSQL: `FOREIGN KEY (workspace_id, registration_id) REFERENCES
 * property_registrations (workspace_id, id) ON DELETE CASCADE`.
 *
 * Additive + driver-guarded: SQLite keeps its registered deviation
 * (decision D-7b — the single-column FK and its history are untouched
 * there). The existing `(workspace_id, registration_id, created_at)`
 * index covers the FK lookups. Data safety: up() refuses to run if any
 * live row has drifted off its registration's workspace (the orphan
 * drift sweep must be able to pass first). No other edge needed
 * conversion — the H1.4 catalog recheck found all remaining R9-D1
 * exceptions already composite in the shipped migrations.
 */
return new class extends Migration
{
    private const SINGLE_FK = 'property_registration_history_registration_id_foreign';

    private const COMPOSITE_FK = 'property_registration_history_workspace_registration_fk';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (Schema::hasTable('property_registration_history')
            && collect(DB::select(
                "SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = 'property_registration_history'::regclass",
                [self::COMPOSITE_FK],
            ))->isNotEmpty()) {
            return; // already converted
        }

        $drift = DB::table('property_registration_history AS h')
            ->join('property_registrations AS r', 'h.registration_id', '=', 'r.id')
            ->whereColumn('h.workspace_id', '!=', 'r.workspace_id')
            ->count();

        if ($drift > 0) {
            throw new RuntimeException(
                "property_registration_history has {$drift} row(s) off their registration's workspace; "
                .'run the orphan sweep before converting the foreign key.'
            );
        }

        Schema::table('property_registration_history', function (Blueprint $table): void {
            $table->dropForeign(self::SINGLE_FK);
        });

        DB::statement(
            'ALTER TABLE property_registration_history ADD CONSTRAINT '.self::COMPOSITE_FK.' '
            .'FOREIGN KEY (workspace_id, registration_id) '
            .'REFERENCES property_registrations (workspace_id, id) '
            .'ON DELETE CASCADE'
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE property_registration_history DROP CONSTRAINT IF EXISTS '.self::COMPOSITE_FK);

        Schema::table('property_registration_history', function (Blueprint $table): void {
            $table->foreign('registration_id')
                ->references('id')->on('property_registrations')
                ->cascadeOnDelete();
        });
    }
};
