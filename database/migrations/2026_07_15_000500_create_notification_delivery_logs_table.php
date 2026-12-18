<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * notification_delivery_logs — the outbound-communication telemetry
 * (assignment R8, UC-19): every mail (and, once a provider is chosen, SMS)
 * attempt is recorded by Notifications\DeliveryLogger — channel, recipient,
 * notification class, the business context that triggered it, the outcome,
 * attempts and the failure reason.
 *
 * PRIVACY (the R8 contract): no message bodies, no rendered HTML, no
 * template variables — only envelope metadata. The row is written once
 * (append-only, created_at only); a retry is a NEW row.
 *
 * workspace_id is NULLABLE (deviation R8-D5): platform-level deliveries
 * (admin messages, password resets) have no workspace; workspace-scoped
 * deliveries anchor through it. recipient_user_id is SET NULL so the audit
 * survives the recipient's anonymisation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_delivery_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->nullable()->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 20)->default('mail');
            $table->string('notification_class', 150)->nullable();
            $table->string('context_type', 30)->nullable();
            $table->unsignedBigInteger('context_id')->nullable();
            $table->string('status', 12)->default('sent');
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['workspace_id', 'created_at']);
            $table->index(['recipient_user_id', 'created_at']);
            $table->index(['context_type', 'context_id']);
            $table->index(['status', 'created_at']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE notification_delivery_logs ADD CONSTRAINT notification_delivery_logs_status_check CHECK (status IN ('sent','failed'))");
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER notification_delivery_logs_status_insert_check
                BEFORE INSERT ON "notification_delivery_logs"
                FOR EACH ROW WHEN NEW."status" NOT IN ('sent','failed')
                BEGIN SELECT RAISE(ABORT, 'status must be sent or failed'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE notification_delivery_logs DROP CONSTRAINT IF EXISTS notification_delivery_logs_status_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS notification_delivery_logs_status_insert_check');
        }

        Schema::dropIfExists('notification_delivery_logs');
    }
};
