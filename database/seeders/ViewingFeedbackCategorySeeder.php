<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use Illuminate\Database\Seeder;

/**
 * ViewingFeedbackCategorySeeder — the global standardised reason
 * vocabulary (FINAL-INTEGRATED-SCHEMA §2.6.5). firstOrCreate on `code`
 * (idempotent); re-seeds keep the admin's is_active choices.
 */
class ViewingFeedbackCategorySeeder extends Seeder
{
    /** @var list<array{code: string, label: string, sort_order: int}> */
    private const VOCABULARY = [
        ['code' => 'PRICE_HIGH', 'label' => 'Price above expectations', 'sort_order' => 10],
        ['code' => 'LOCATION_FAR', 'label' => 'Location inconvenient', 'sort_order' => 20],
        ['code' => 'SIZE_TOO_SMALL', 'label' => 'Unit too small for the household', 'sort_order' => 30],
        ['code' => 'CONDITION_POOR', 'label' => 'Condition below expectations', 'sort_order' => 40],
        ['code' => 'FOUND_ALTERNATIVE', 'label' => 'Found another option already', 'sort_order' => 50],
        ['code' => 'FINANCING_ISSUE', 'label' => 'Budget or financing constraints', 'sort_order' => 60],
        ['code' => 'OTHER', 'label' => 'Other reason (see staff summary)', 'sort_order' => 90],
    ];

    public function run(): void
    {
        foreach (self::VOCABULARY as $entry) {
            $category = ViewingFeedbackCategory::query()->firstOrNew(['code' => $entry['code']]);
            $category->label = $entry['label'];
            $category->sort_order = $entry['sort_order'];
            if (! $category->exists) {
                $category->is_active = true;
            }
            $category->save();
        }
    }
}
