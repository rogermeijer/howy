<?php

namespace Database\Factories;

use App\Models\EntityRelationType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EntityRelationType>
 */
class EntityRelationTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
            'inverse_name' => null,
            'shares_knowledge' => false,
        ];
    }
}
