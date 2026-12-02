<?php

namespace Database\Factories;

use App\Models\EntityType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EntityType>
 */
class EntityTypeFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ucfirst(fake()->unique()->word()),
            'description' => 'Een organisatie waar wij voor werken.',
            'identification' => null,
        ];
    }
}
