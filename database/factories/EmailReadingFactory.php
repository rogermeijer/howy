<?php

namespace Database\Factories;

use App\Enums\EmailIntent;
use App\Models\EmailReading;
use App\Models\Run;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<EmailReading>
 */
class EmailReadingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => Run::factory(),
            'intent' => EmailIntent::Question,
            'intent_confidence' => 0.9,
            'language' => 'nl',
        ];
    }
}
