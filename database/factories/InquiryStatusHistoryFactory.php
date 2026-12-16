<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InquiryStatusHistory>
 */
class InquiryStatusHistoryFactory extends Factory
{
    /** @var class-string<InquiryStatusHistory> */
    protected $model = InquiryStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inquiry_id' => ClientInquiry::factory(),
            'old_status' => fake()->randomElement(['new', 'assigned', 'in_progress']),
            'new_status' => fake()->randomElement(['assigned', 'in_progress', 'converted', 'closed']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (InquiryStatusHistory $history): void {
            // The workspace rides the parent inquiry — the child's
            // workspace_id must match (composite child FK + isolation).
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->inquiry->workspace_id;
            }
        });
    }

    public function forInquiry(ClientInquiry $inquiry): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $inquiry->workspace_id,
            'inquiry_id' => $inquiry->id,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (): array => ['changed_by_user_id' => null]);
    }
}
