<?php

namespace App\Jobs\Mail;

use App\Enums\InterpretationMode;
use App\Enums\OutboundMailKind;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Knowledge\Actions\LearnStatements;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Mail\Interpretation\EmailInterpreter;
use App\Services\Mail\Interpretation\ReplyComposer;
use App\Services\Mail\Interpretation\ThreadReplier;
use App\Services\Mail\MailNovelty;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Learns from what a mail tells: its statements are held against what is
 * known, and what is new waits for approval. What was known already gets the
 * mail as one more source. Only then is the mail's text remembered as read:
 * had learning failed, a forward of it must still be news.
 */
class LearnFromMail extends MailRunJob
{
    public function handle(
        LearnStatements $action,
        EmailInterpreter $interpreter,
        MailNovelty $novelty,
        FactSources $sources,
        ReplyComposer $composer,
        ThreadReplier $replier,
        RunLedger $ledger,
        RunRecorder $steps,
    ): void {
        $run = $this->currentRun();
        $email = $run->email;
        $reading = $run->parent?->reading;

        if ($email === null || $reading === null) {
            return;
        }

        $ledger->begin($run);
        $locale = $composer->locale($reading->language, Tenancy::account()->locale);
        $outcome = $action->learn($run, $email, $locale, $email->received_at?->toDateString(), $this->decided($run, $email));

        $this->confirmKnown($run, $email, $sources);

        // Copied, or to a sender Howy may not answer, Howy never writes: the
        // conflict is only flagged.
        if ($outcome === RunOutcome::Conflict && $reading->mode === InterpretationMode::Addressed && $reading->sender_access->answers()) {
            $steps->run($run, RunStepType::Reply, function () use ($run, $email, $locale, $composer, $replier): array {
                $statements = $run->statements()->get();
                $outbound = $replier->reply($run, $email, $composer->conflict($statements, $this->conflictSources($statements), $locale), OutboundMailKind::Conflict);

                return ['outbound_mail_id' => $outbound->id, 'status' => $outbound->status->value];
            });
        }

        $interpreter->remember($email, $novelty->read($email)->unseen, $reading->historyVersion);
        // Someone may have decided on it already: its outcome is on the run.
        $ledger->complete($run->refresh());
        $this->afterwards($email, $run);
    }

    /**
     * What people decided before: about this mail's own statements, and what
     * they turned down in the rest of the thread.
     *
     * @return Collection<int, Statement>
     */
    private function decided(Run $run, Email $email): Collection
    {
        return Statement::query()
            ->with('run')
            ->where('run_id', '!=', $run->id)
            ->where(fn (Builder $query) => $query
                ->whereHas('run', fn (Builder $query) => $query->where('email_id', $email->id))
                ->orWhere(fn (Builder $query) => $query
                    ->where('review', StatementReviewStatus::Rejected)
                    ->whereHas('run.email', fn (Builder $query) => $query
                        ->where('mailbox_id', $email->mailbox_id)
                        ->whereNotNull('provider_thread_id')
                        ->where('provider_thread_id', $email->provider_thread_id))))
            ->latest('id')
            ->get();
    }

    /**
     * What the mail says that is known already: the mail is one more source
     * of it. It changes nothing that is known, so it waits for nobody.
     */
    private function confirmKnown(Run $run, Email $email, FactSources $sources): void
    {
        $ids = $run->statements()->where('verdict', StatementVerdict::Duplicate)->whereNotNull('existing_fact_id')->pluck('existing_fact_id');

        foreach (KnowledgeFact::query()->whereKey($ids)->get() as $known) {
            if ($sources->canConfirm($known)) {
                $sources->confirmByMail($known, $email);
            }
        }
    }

    /**
     * Where each conflicting fact comes from, to cite it in the reply.
     *
     * @param  Collection<int, Statement>  $statements
     * @return array<int, array{type: 'document'|'email', id: int, title: string, section_id: int|null, heading_path: string|null, page: int|null}>
     */
    private function conflictSources(Collection $statements): array
    {
        $ids = $statements->where('verdict', StatementVerdict::Conflict)->pluck('existing_fact_id')->filter();
        $sources = [];

        foreach (KnowledgeFact::query()->with(['document', 'section'])->whereKey($ids)->get() as $fact) {
            $sources[$fact->id] = $fact->source_type === 'email'
                ? ['type' => 'email', 'id' => $fact->source_id, 'title' => (string) Email::query()->whereKey($fact->source_id)->value('subject'), 'section_id' => null, 'heading_path' => null, 'page' => null]
                : ['type' => 'document', 'id' => (int) $fact->document_id, 'title' => $fact->documentTitle(), 'section_id' => $fact->section_id, 'heading_path' => $fact->section?->heading_path, 'page' => $fact->page_from];
        }

        return $sources;
    }
}
