<?php

namespace Tests\Concerns;

use App\Enums\EmailIntent;
use App\Enums\InterpretationMode;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\SenderAccess;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Models\Answer;
use App\Models\Email;
use App\Models\EmailReading;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\Statement;
use App\Services\Runs\RunLedger;
use Tests\Support\Interpreted;

/**
 * Mail Howy read, arranged without reading it. Call inside Tenancy::for().
 */
trait ReadsMail
{
    /**
     * A mail as if it was read, with the runs that set off.
     *
     * @param  list<array<string, mixed>>  $statements  as Statement attributes
     * @param  array<string, mixed>|null  $answer  as Answer attributes
     */
    protected function mailRead(
        Email $email,
        RunOutcome $outcome = RunOutcome::NoAction,
        ?EmailIntent $intent = null,
        array $statements = [],
        ?array $answer = null,
        InterpretationMode $mode = InterpretationMode::Addressed,
        SenderAccess $access = SenderAccess::LearnAndAnswer,
        ?string $summary = null,
    ): Interpreted {
        $read = Run::factory()->reading($email)->done()->create(['outcome' => $outcome]);

        EmailReading::factory()->for($read)->create([
            'email_id' => $email->id,
            'mode' => $mode,
            'sender_access' => $access,
            'intent' => $intent ?? ($statements !== [] ? EmailIntent::Information : EmailIntent::Question),
            'intent_confidence' => 0.8,
            'summary' => $summary,
        ]);

        if ($answer !== null) {
            $run = Run::factory()->reading($email)->childOf($read)->done()->create(['kind' => RunKind::Answer, 'outcome' => $outcome]);
            Answer::factory()->for($run)->create($answer);
        }

        if ($statements !== []) {
            $run = Run::factory()->reading($email)->childOf($read)->done()->create(['kind' => RunKind::Learn, 'outcome' => $outcome]);

            foreach ($statements as $position => $statement) {
                Statement::factory()->for($run)->create([
                    'position' => $position,
                    'verdict' => StatementVerdict::New,
                    'review' => StatementReviewStatus::Pending,
                    ...$statement,
                ]);
            }

            if ($run->statements()->get()->contains(fn (Statement $statement): bool => $statement->isPending())) {
                RunStep::factory()->for($run)->waiting(RunStepType::ConfirmStatements)->create();
            }

            if ($run->statements()->get()->contains(fn (Statement $statement): bool => $statement->hasOpenRequest())) {
                RunStep::factory()->for($run)->waiting(RunStepType::ConfirmSenderRequest)->create();
            }
        }

        app(RunLedger::class)->settle($read);

        return new Interpreted($email);
    }

    /**
     * A mail on its way to be read.
     */
    protected function mailBeingRead(Email $email): Run
    {
        return Run::factory()->reading($email)->create(['status' => RunStatus::Running, 'started_at' => now()]);
    }
}
