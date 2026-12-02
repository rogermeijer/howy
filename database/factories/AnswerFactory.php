<?php

namespace Database\Factories;

use App\Enums\RunKind;
use App\Models\Answer;
use App\Models\Run;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<Answer>
 */
class AnswerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => Run::factory()->state(['kind' => RunKind::Answer])->done(),
            'question' => 'Hoeveel vakantiedagen heb ik per jaar?',
        ];
    }
}
