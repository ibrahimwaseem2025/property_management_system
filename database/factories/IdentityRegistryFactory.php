<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Country;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IdentityRegistry>
 */
class IdentityRegistryFactory extends Factory
{
    /** @var class-string<IdentityRegistry> */
    protected $model = IdentityRegistry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Encrypted + blind-hashed through the production vault so factory
        // rows are indistinguishable from live rows (ciphertext ≠ plaintext
        // assertions hold for seeded test data too).
        $vault = app(IdentityVault::class);
        $number = 'A'.$this->faker->unique()->numerify('######');

        return [
            'workspace_id' => Workspace::factory(),
            'document_type' => 'national_id',
            'id_number_encrypted' => $vault->encrypt($vault->normalise($number)),
            'id_hash' => $vault->blindHash('national_id', $vault->normalise($number)),
            'issuing_country_id' => Country::factory(),
            'issued_at' => fake()->boolean(60) ? fake()->dateTimeBetween('-8 years', '-1 year')->format('Y-m-d') : null,
            'expires_at' => fake()->boolean(60) ? fake()->dateTimeBetween('+1 year', '+10 years')->format('Y-m-d') : null,
        ];
    }

    /**
     * A specific document number (normalised like the live write path).
     */
    public function forNumber(string $rawNumber, string $documentType = 'national_id'): static
    {
        return $this->state(function () use ($rawNumber, $documentType): array {
            $vault = app(IdentityVault::class);
            $normalised = $vault->normalise($rawNumber);

            return [
                'document_type' => $documentType,
                'id_number_encrypted' => $vault->encrypt($normalised),
                'id_hash' => $vault->blindHash($documentType, $normalised),
            ];
        });
    }

    /**
     * A passport row.
     */
    public function passport(): static
    {
        return $this->state(fn (): array => ['document_type' => 'passport']);
    }
}
