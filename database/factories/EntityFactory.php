<?php

namespace Database\Factories;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use App\Models\Entity;
use App\Models\EntityType;
use App\Services\Knowledge\Entities\EntityNames;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Entity>
 */
class EntityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entity_type_id' => EntityType::factory(),
            'name' => fake()->unique()->company(),
            'normalized_name' => fn (array $attributes): string => EntityNames::normalize($attributes['name']),
            'origin' => EntityOrigin::Manual,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Entity $entity) => $entity->identifiers()->create([
            'kind' => EntityIdentifierKind::Name,
            'value' => $entity->name,
            'normalized_value' => $entity->normalized_name,
            'origin' => EntityOrigin::Manual,
        ]));
    }

    public function archived(): static
    {
        return $this->state(['status' => EntityStatus::Archived]);
    }
}
