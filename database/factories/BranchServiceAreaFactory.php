<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BranchServiceArea>
 */
class BranchServiceAreaFactory extends Factory
{
    /** @var class-string<BranchServiceArea> */
    protected $model = BranchServiceArea::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // workspace_id is resolved to the branch's workspace (the
            // composite FK (workspace_id, branch_id) → branches(workspace_id,
            // id) rejects a mismatched pair) — see configure().
            'branch_id' => Branch::factory(),
            'island_id' => Island::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (BranchServiceArea $area): void {
            // Only fill workspace_id when the caller did not supply one —
            // the composite FK (workspace_id, branch_id) rejects a row whose
            // workspace doesn't match the branch's.
            if (! array_key_exists('workspace_id', $area->getAttributes())) {
                $area->workspace_id = $area->branch->workspace_id;
            }
        });
    }
}
