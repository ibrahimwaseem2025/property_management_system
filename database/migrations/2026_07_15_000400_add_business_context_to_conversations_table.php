<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * add_business_context_to_conversations_table — the additive, kit-safe
 * extension for staff-mediated messaging (data-dictionary §1.2, BR-84):
 *
 *  - `kind` `internal|mediated` — a mediated thread involves an owner or
 *    client plus at least one staff participant who can read everything;
 *    the kit's own 1:1/group chats stay `internal` and behave unchanged.
 *  - `context_type` + `context_id` — what the thread is about (property,
 *    application, lease, maintenance_request); indexed as a pair so the
 *    context lookup stays an index seek.
 *  - `branch_id` — the branch responsible for supervision (SET NULL:
 *    archiving a branch must not orphan its threads).
 *
 * No workspace column: conversations live on the central connection and
 * their tenancy rides the participants (the kit doctrine).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->string('kind', 12)->default('internal')->after('is_group');
            $table->string('context_type', 30)->nullable()->after('last_message_at');
            $table->unsignedBigInteger('context_id')->nullable()->after('context_type');
            $table->foreignId('branch_id')->nullable()->after('context_id')->constrained('branches')->nullOnDelete();

            $table->index(['context_type', 'context_id']);
            $table->index('kind');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            Schema::table('conversations', function (Blueprint $table): void {
                $table->dropIndex(['context_type', 'context_id']);
                $table->dropIndex(['kind']);
                $table->dropColumn(['kind', 'context_type', 'context_id', 'branch_id']);
            });

            return;
        }

        // SQLite refuses ALTER DROP COLUMN for columns covered by an index
        // OR a foreign-key definition (branch_id carries one), so the R8
        // extension reverses through the classic rebuild: recreate the
        // ORIGINAL kit table (2026_04_19_100000 shape), copy the rows,
        // swap, and restore the kit's own indexes.
        DB::statement(<<<'SQL'
            CREATE TABLE "conversations_rebuild" (
                "id" integer primary key autoincrement not null,
                "title" varchar not null,
                "is_group" integer not null default '0',
                "created_by" integer null,
                "last_message_at" datetime null,
                "created_at" datetime null,
                "updated_at" datetime null,
                constraint "conversations_created_by_foreign" foreign key ("created_by") references "users" ("id") on delete set null
            )
        SQL);
        DB::statement(
            'INSERT INTO "conversations_rebuild" (id, title, is_group, created_by, last_message_at, created_at, updated_at) '
            .'SELECT id, title, is_group, created_by, last_message_at, created_at, updated_at FROM "conversations"',
        );
        DB::statement('DROP TABLE "conversations"');
        DB::statement('ALTER TABLE "conversations_rebuild" RENAME TO "conversations"');
        DB::statement('CREATE INDEX "conversations_is_group_last_message_at_index" ON "conversations" ("is_group", "last_message_at")');
        DB::statement('CREATE INDEX "conversations_last_message_at_index" ON "conversations" ("last_message_at")');
    }
};
