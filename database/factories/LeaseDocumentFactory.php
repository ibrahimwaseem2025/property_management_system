<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaseDocument>
 */
class LeaseDocumentFactory extends Factory
{
    /** @var class-string<LeaseDocument> */
    protected $model = LeaseDocument::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lease_id' => Lease::factory(),
            'document_version' => 1,
            'document_type' => 'contract',
            'terms_snapshot' => [
                'monthly_rent' => '15000.00',
                'duration_months' => 12,
                'currency_code' => 'MVR',
            ],
            'document_hash' => hash('sha256', fake()->unique()->sha256()),
            'is_final' => false,
            'generated_at' => now(),
            'created_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (LeaseDocument $document): void {
            if (! array_key_exists('workspace_id', $document->getAttributes())) {
                $document->workspace_id = $document->lease->workspace_id;
            }
        });
    }

    public function forLease(Lease $lease, int $version = 1): static
    {
        return $this->state(fn () => [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'document_version' => $version,
        ]);
    }

    public function finalised(): static
    {
        return $this->state(fn (): array => ['is_final' => true]);
    }
}
