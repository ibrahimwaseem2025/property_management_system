<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Files\Models\FileItem;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyMedia>
 */
class PropertyMediaFactory extends Factory
{
    /** @var class-string<PropertyMedia> */
    protected $model = PropertyMedia::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `workspace_id` resolves to the property's workspace (the
            // composite FK rejects mismatches); the underlying file is
            // created in the SAME workspace — see configure().
            'property_id' => Property::factory(),
            'file_item_id' => null, // resolved in configure()
            'caption' => fake()->boolean(70) ? fake()->randomElement(['Street view', 'Living room', 'Balcony', 'Bedroom', 'Kitchen']) : null,
            'display_order' => 0,
            'is_primary' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyMedia $media): void {
            if (! array_key_exists('workspace_id', $media->getAttributes())) {
                $media->workspace_id = $media->property->workspace_id;
            }

            if (! array_key_exists('file_item_id', $media->getAttributes())) {
                // The gallery file lives in the same workspace.
                $media->file_item_id = FileItem::factory()->createOne([
                    'workspace_id' => $media->workspace_id,
                    'user_id' => User::factory(),
                ])->id;
            }
        });
    }

    public function primary(): static
    {
        return $this->state(fn (): array => ['is_primary' => true]);
    }

    public function ordered(int $order): static
    {
        return $this->state(fn (): array => ['display_order' => $order]);
    }
}
