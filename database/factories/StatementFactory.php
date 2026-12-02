<?php

namespace Database\Factories;

use App\Enums\RunKind;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Knowledge\Facts\FactWriter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<Statement>
 */
class StatementFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => Run::factory()->state(['kind' => RunKind::Learn])->done(),
            'position' => 0,
            'statement' => fake()->unique()->sentence(),
            'content_hash' => fn (array $attributes): string => FactWriter::hash((string) $attributes['statement']),
            'verdict' => StatementVerdict::New,
            'review' => StatementReviewStatus::Pending,
        ];
    }
}
