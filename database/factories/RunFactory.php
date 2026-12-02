<?php

namespace Database\Factories;

use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Run;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<Run>
 */
class RunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => RunKind::Read,
            'trigger' => RunTrigger::Mail,
            'status' => RunStatus::Queued,
        ];
    }

    public function reading(Email $email): static
    {
        return $this->state(['kind' => RunKind::Read, 'trigger' => RunTrigger::Mail, 'email_id' => $email->id, 'title' => $email->subject]);
    }

    public function learning(DocumentVersion $version): static
    {
        return $this->state(['kind' => RunKind::Learn, 'trigger' => RunTrigger::Upload, 'document_version_id' => $version->id, 'title' => $version->original_filename]);
    }

    public function childOf(Run $parent): static
    {
        return $this->state(['parent_id' => $parent->id, 'root_id' => $parent->rootKey()]);
    }

    /**
     * Its work is done.
     */
    public function done(): static
    {
        return $this->state(['status' => RunStatus::Done, 'started_at' => now(), 'worked_at' => now(), 'finished_at' => now()]);
    }
}
