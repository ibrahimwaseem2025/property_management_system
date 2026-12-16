<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * viewing_feedback_reasons — the pivot tying one feedback record to the
 * standardised categories (§2.6.5). Composite PK (pure pivot). Follows the
 * implemented R1 pivot convention (client_preferred_islands et al.): the
 * parent row is already workspace-safe, so the pivot itself carries simple
 * FKs — the feedback side CASCADEs, the category side RESTRICTs (a
 * category in use keeps its rows — historical percentages must never
 * shift). Recorded in the R5 phase log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewing_feedback_reasons', function (Blueprint $table): void {
            $table->unsignedBigInteger('viewing_feedback_id');
            $table->unsignedBigInteger('feedback_category_id');

            $table->primary(['viewing_feedback_id', 'feedback_category_id']);

            $table->foreign('viewing_feedback_id', 'viewing_feedback_reasons_feedback_fk')
                ->references('id')->on('viewing_feedback')->cascadeOnDelete();
            $table->foreign('feedback_category_id', 'viewing_feedback_reasons_category_fk')
                ->references('id')->on('viewing_feedback_categories')->restrictOnDelete();

            // The dashboard's reason-percentage scan.
            $table->index('feedback_category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewing_feedback_reasons');
    }
};
