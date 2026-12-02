<?php

namespace Database\Factories;

use App\Enums\DocumentFormat;
use App\Enums\ProcessingStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Run;
use App\Models\RunStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<DocumentVersion>
 */
class DocumentVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $hash = hash('sha256', fake()->unique()->uuid());

        return [
            'document_id' => Document::factory(),
            'version_number' => 1,
            'original_filename' => 'handboek.pdf',
            'mime_type' => DocumentFormat::Pdf->mimeType(),
            'size_bytes' => 120_000,
            'disk' => 'knowledge',
            'path' => "test/{$hash}.pdf",
            'sha256' => $hash,
            'page_count' => 12,
            'approved_at' => now(),
        ];
    }

    /**
     * Processed and waiting for an administrator to approve it.
     */
    public function awaitingReview(): static
    {
        return $this->status(ProcessingStatus::Review)->state(['approved_at' => null]);
    }

    /**
     * Where it stands, by the run that says so.
     */
    public function status(ProcessingStatus $status): static
    {
        if ($status === ProcessingStatus::Rejected) {
            return $this->state(['approved_at' => null, 'rejected_at' => now()]);
        }

        return $this->afterCreating(function (DocumentVersion $version) use ($status): void {
            $run = Run::factory()->learning($version)->create(['outcome' => $status === ProcessingStatus::Review ? RunOutcome::Added : null]);

            [$runStatus, $step] = match ($status) {
                ProcessingStatus::Queued => [RunStatus::Queued, null],
                ProcessingStatus::Failed => [RunStatus::Failed, RunStepType::Extract],
                ProcessingStatus::Review => [RunStatus::ActionRequired, RunStepType::ConfirmPublish],
                ProcessingStatus::Ready, ProcessingStatus::Searchable => [RunStatus::Done, RunStepType::Reconcile],
                ProcessingStatus::Extracting => [RunStatus::Running, RunStepType::Extract],
                ProcessingStatus::Structuring => [RunStatus::Running, RunStepType::Structure],
                ProcessingStatus::Contextualizing => [RunStatus::Running, RunStepType::Contextualize],
                ProcessingStatus::Embedding => [RunStatus::Running, RunStepType::Embed],
                default => [RunStatus::Running, RunStepType::Enrich],
            };

            $run->update([
                'status' => $runStatus,
                'started_at' => now(),
                'worked_at' => in_array($runStatus, [RunStatus::Done, RunStatus::ActionRequired], true) ? now() : null,
            ]);

            if ($step === RunStepType::ConfirmPublish) {
                RunStep::factory()->for($run)->waiting($step)->create();
            } elseif ($step !== null) {
                RunStep::factory()->for($run)->create(['step' => $step, 'status' => match ($runStatus) {
                    RunStatus::Failed => StepStatus::Failed,
                    RunStatus::Running => StepStatus::Running,
                    default => StepStatus::Succeeded,
                }, 'started_at' => now()]);
            }

            $version->unsetRelation('currentRun');
        });
    }
}
