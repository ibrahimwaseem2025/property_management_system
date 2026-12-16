<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientInquiry>
 */
class ClientInquiryFactory extends Factory
{
    /** @var class-string<ClientInquiry> */
    protected $model = ClientInquiry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $anonymous = fake()->boolean(40);

        return [
            // `branch_id` resolves in configure(): the listing's branch when
            // the caller pinned one, otherwise a fresh branch of the FINAL
            // workspace (composite-FK safety).
            'inquiry_reference' => 'INQ-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'contact_name' => $anonymous ? fake()->name() : null,
            'contact_phone' => $anonymous ? '+960 '.fake()->numerify('7######') : null,
            'contact_email' => $anonymous && fake()->boolean(50) ? fake()->safeEmail() : null,
            'source' => fake()->randomElement(['portal', 'phone', 'walk_in', 'web', 'other']),
            'subject' => fake()->boolean(70) ? fake()->sentence(4) : null,
            'message' => fake()->boolean(50) ? fake()->paragraph() : null,
            'status' => 'new',
            'created_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ClientInquiry $inquiry): void {
            $attributes = $inquiry->getAttributes();

            if (! array_key_exists('branch_id', $attributes)) {
                $listingId = $attributes['listing_id'] ?? null;
                $listing = $listingId !== null ? PropertyListing::query()->withoutGlobalScope('workspace')->find($listingId) : null;

                $inquiry->branch_id = $listing !== null ? $listing->branch_id
                    : Branch::factory()->createOne(['workspace_id' => $inquiry->workspace_id])->id;
            }

            if (! array_key_exists('workspace_id', $attributes)) {
                $branch = Branch::query()->withoutGlobalScope('workspace')->find($inquiry->branch_id);
                $inquiry->workspace_id = $branch !== null ? $branch->workspace_id : $inquiry->workspace_id;
            }
        });
    }

    /**
     * Pin to an existing workspace (keeps the composite FKs consistent).
     */
    public function inWorkspace($workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace instanceof Workspace ? $workspace->id : $workspace,
        ]);
    }

    /**
     * A portal inquiry referencing one offer.
     */
    public function forListing(PropertyListing $listing): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $listing->workspace_id,
            'branch_id' => $listing->branch_id,
            'listing_id' => $listing->id,
            'property_id' => $listing->property_id,
            'source' => 'portal',
        ]);
    }

    /**
     * An identified inquiry (client profile linked).
     */
    public function fromClient(ClientProfile $client): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $client->workspace_id,
            'client_profile_id' => $client->id,
            'contact_name' => null,
            'contact_phone' => null,
            'contact_email' => null,
        ]);
    }

    // ── Status states (the runtime write path is InquiryLifecycle's alone;
    // factories bypass mass assignment) ─────────────────────────────────────

    public function assigned(): static
    {
        return $this->state(fn (): array => ['status' => 'assigned', 'assigned_to_user_id' => User::factory()]);
    }

    public function inProgress(): static
    {
        return $this->state(fn (): array => ['status' => 'in_progress', 'assigned_to_user_id' => User::factory()]);
    }

    public function converted(): static
    {
        return $this->state(fn (): array => ['status' => 'converted']);
    }

    public function closed(): static
    {
        return $this->state(fn (): array => ['status' => 'closed']);
    }
}
