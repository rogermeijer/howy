<?php

namespace App\Services\Runs;

use App\Enums\RunKind;
use App\Enums\RunTrigger;
use App\Jobs\Mail\AddAttachmentToKnowledge;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\InterpretEmail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Answer;
use App\Models\EntityLink;
use App\Models\EntityMentionTarget;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Mail\MailAttachments;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Runs a run again, as a new one: the old one stays as it was, as history. A
 * mail is read again whole; a run it set off does its own work again, with
 * what it was given. A reply that went out is never sent twice (ThreadReplier).
 */
class RunAgain
{
    public function __construct(
        private readonly RunLedger $ledger,
        private readonly DocumentRuns $documents,
        private readonly RunPresenter $presenter,
        private readonly MailAttachments $attachments,
    ) {}

    public function start(Run $run, User $by): void
    {
        if (! $this->presenter->canRerun($run)) {
            throw new InvalidArgumentException('This run cannot be run again.');
        }

        match (true) {
            $run->kind === RunKind::Read => InterpretEmail::dispatch((int) $run->email_id, force: true, userId: $by->id),
            $run->kind === RunKind::Answer => $this->answer($run, $by),
            $run->learnsFromText() => $this->learn($run, $by),
            default => $this->document($run, $by),
        };
    }

    private function document(Run $run, User $by): void
    {
        $version = $run->documentVersion;

        if ($version === null) {
            return;
        }

        // Turned down, its file went: it is fetched from its mail again.
        $carrier = $version->isRejected() ? $this->attachments->carrier($version) : null;

        $carrier !== null
            ? AddAttachmentToKnowledge::dispatch($carrier->email_id, $carrier->position, $by->id)
            : $this->documents->start($version, RunTrigger::Manual, by: $by);
    }

    private function answer(Run $run, User $by): void
    {
        $answer = $run->answer ?? throw new InvalidArgumentException('This run cannot be run again.');

        $again = DB::transaction(function () use ($run, $answer, $by): Run {
            $this->ledger->supersede($run);
            $again = $this->again($run, $by);
            Answer::create(['run_id' => $again->id, ...$answer->only(['question', 'language', 'entity_ids'])]);

            return $again;
        });

        AnswerFromMail::dispatch($again->id)->afterCommit();
    }

    /**
     * The run before it makes way once the new one has learned
     * (LearnStatements): until then what it proposed can still be decided on.
     */
    private function learn(Run $run, User $by): void
    {
        $again = DB::transaction(function () use ($run, $by): Run {
            $again = $this->again($run, $by);

            foreach ($run->statements()->with(['entityLinks', 'mentionTargets'])->get() as $statement) {
                $copy = Statement::create(['run_id' => $again->id, ...$statement->only([
                    'position', 'statement', 'content_hash', 'subject', 'valid_from', 'flag', 'from_history', 'corrects_id', 'choice',
                ])]);

                foreach ($statement->entityLinks as $link) {
                    EntityLink::create(['statement_id' => $copy->id, ...$link->only(['entity_id', 'origin', 'confidence', 'created_by_user_id'])]);
                }

                foreach ($statement->mentionTargets as $target) {
                    EntityMentionTarget::create(['entity_mention_id' => $target->entity_mention_id, 'statement_id' => $copy->id]);
                }
            }

            return $again;
        });

        LearnFromMail::dispatch($again->id)->afterCommit();
    }

    private function again(Run $run, User $by): Run
    {
        return $this->ledger->start($run->kind, RunTrigger::Manual, $run->email, parent: $run->parent, by: $by, previous: $run);
    }
}
