<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * viewing_feedback_categories — the GLOBAL reference vocabulary of the
 * standardised feedback reasons (§2.6.5). No workspace_id by design
 * (reference-table convention §1): the owner-dashboard percentages compare
 * like with like across the business. The seeder ships the approved codes
 * (PRICE_HIGH, LOCATION_FAR, …).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewing_feedback_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('label', 120);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewing_feedback_categories');
    }
};
