<?php

namespace Database\Factories;

use App\Enums\ConfirmationAudience;
use App\Enums\ConfirmationChannel;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\Run;
use App\Models\RunStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<RunStep>
 */
class RunStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => Run::factory(),
            'step' => RunStepType::Extract,
            'status' => StepStatus::Succeeded,
        ];
    }

    public function waiting(RunStepType $step): static
    {
        return $this->state([
            'step' => $step,
            'status' => StepStatus::Waiting,
            'requires_confirmation' => true,
            'asked' => ConfirmationAudience::Admins,
            'channel' => ConfirmationChannel::App,
        ]);
    }
}
