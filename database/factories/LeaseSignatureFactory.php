<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaseSignature>
 */
class LeaseSignatureFactory extends Factory
{
    /** @var class-string<LeaseSignature> */
    protected $model = LeaseSignature::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->awaitingSignatures()->createOne();
        $document = LeaseDocument::factory()->forLease($lease)->createOne();
        $role = fake()->randomElement(['owner', 'client']);

        return [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'lease_document_id' => $document->id,
            'signer_user_id' => $role === 'owner'
                ? $lease->ownerProfile->user_id
                : $lease->clientProfile->user_id,
            'owner_profile_id' => $role === 'owner' ? $lease->owner_profile_id : null,
            'client_profile_id' => $role === 'client' ? $lease->client_profile_id : null,
            'signer_role' => $role,
            'document_hash_at_signing' => $document->document_hash,
            'status' => 'pending',
        ];
    }

    public function forDocument(LeaseDocument $document, string $role, int $userId): static
    {
        $lease = $document->lease;

        return $this->state(fn () => [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'lease_document_id' => $document->id,
            'signer_user_id' => $userId,
            'owner_profile_id' => $role === 'owner' ? $lease->owner_profile_id : null,
            'client_profile_id' => $role === 'client' ? $lease->client_profile_id : null,
            'signer_role' => $role,
            'document_hash_at_signing' => $document->document_hash,
        ]);
    }

    public function signed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'signed',
            'signature_method' => 'typed_name',
            'typed_name' => fake()->name(),
            'signed_at' => now(),
            'ip_address' => fake()->localIpv4(),
            'consent_text_version' => '2026-06',
        ]);
    }

    public function declined(): static
    {
        return $this->state(fn (): array => [
            'status' => 'declined',
            'decline_reason' => fake()->sentence(),
        ]);
    }

    public function voided(): static
    {
        return $this->state(fn (): array => ['status' => 'voided']);
    }
}
