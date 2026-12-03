<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\AttachmentDecision;
use App\Enums\DecisionReason;
use App\Enums\EmailIntent;
use App\Enums\EmailSkipReason;
use App\Enums\EntityOrigin;
use App\Enums\FingerprintUse;
use App\Enums\InterpretationMode;
use App\Enums\MentionAnswer;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\SenderAccess;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\RecogniseInDocument;
use App\Jobs\Mail\AnswerFromMail;
use App\Jobs\Mail\LearnFromMail;
use App\Models\Answer;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\EmailReading;
use App\Models\Entity;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Actions\LearnStatements;
use App\Services\Knowledge\Ai\Agents\EmailClassifier;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Entities\EntityCandidates;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\EntityMentions;
use App\Services\Knowledge\Entities\EntityPrompt;
use App\Services\Knowledge\Entities\MentionDraft;
use App\Services\Knowledge\Entities\MentionReading;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use App\Services\Mail\MailAttachments;
use App\Services\Mail\MailFingerprints;
use App\Services\Mail\MailNovelty;
use App\Services\Mail\MailReading;
use App\Services\Mail\PreparedAttachments;
use App\Services\Mail\ThreadContext;
use App\Services\Mail\ThreadDocumentWriter;
use App\Services\Mail\ThreadReading;
use App\Services\Runs\CurrentRun;
use App\Services\Runs\RunLedger;
use App\Services\Runs\RunRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads one mail to a mailbox and decides what has to happen with it, in the
 * role the mailbox has. It does none of that itself: answering its question,
 * learning from what it says and from its attachments are runs of their own.
 *
 * Whether it is read at all comes first, and costs nothing: the same mail
 * through a second mailbox, or one with nothing new in it, is not sent to a
 * model and gets no run, only the reason (Email::$skip_reason). The mailbox's
 * rules decided on arrival already (EmailEligibility).
 *
 * A light model sorts it, with the conversation before it in mind
 * (ThreadContext). Written to the mailbox, Howy answers the sender; only
 * copied, it writes to no one and answers nothing: it files what the people
 * in the conversation say. The mailbox's rules can narrow that per sender
 * (SenderAccess): a sender Howy may not learn from has nothing filed, no
 * attachments taken and no history kept; one it may not answer gets no mail.
 * Every decision is kept with its reason (EmailReading).
 *
 * Mail is read once: of a forward or a reply only what Howy has not read
 * before is a source; what it has read is context. Attachments are documents
 * like uploads.
 *
 * @phpstan-import-type Quote from Email
 * @phpstan-import-type Decision from EmailReading
 */
class EmailInterpreter
{
    /** Enough of a mail to judge it; a longer one is cut, not refused. */
    private const int MAX_PROMPT_CHARS = 12000;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly ReplyComposer $composer,
        private readonly EmailEligibility $eligibility,
        private readonly MailNovelty $novelty,
        private readonly MailFingerprints $fingerprints,
        private readonly MailAttachments $attachments,
        private readonly ThreadDocumentWriter $threads,
        private readonly ThreadContext $context,
        private readonly KnowledgeProfileWriter $profiles,
        private readonly LearnStatements $learning,
        private readonly RunLedger $ledger,
        private readonly RunRecorder $steps,
        private readonly CurrentRun $currentRun,
        private readonly EntityCandidates $candidates,
        private readonly MentionReading $mentionReading,
        private readonly EntityMentions $mentions,
        private readonly EntityLinks $links,
    ) {}

    /**
     * The run that read it; null when it was not read.
     */
    public function interpret(Email $email, InterpretationMode $mode, SenderAccess $access, RunTrigger $trigger = RunTrigger::Mail, ?User $by = null): ?Run
    {
        // Only a forced reading gets here for a mail Howy ignored on arrival:
        // it is read like an imported one. Who may get a reply is still
        // decided by the mailbox when it is sent.
        $access = $access === SenderAccess::Ignore ? SenderAccess::LearnAndAnswer : $access;

        $twin = $this->readElsewhere($email, $mode, $access);

        if ($twin !== null) {
            $this->skip($email, EmailSkipReason::ReadElsewhere, [$twin->id]);

            return null;
        }

        // Written to Howy itself, or read again because someone asked: then
        // what was turned down before is put to them once more.
        $prepared = $this->attachments->prepare($email, again: $trigger === RunTrigger::Manual || $mode === InterpretationMode::Addressed);

        try {
            $novelty = $this->novelty->read($email);

            if ($novelty->nothingNew() && ! $prepared->hasNew() && ! $this->isDirect($email, $mode)) {
                // Where it was read first, to look it up there.
                $this->skip($email, EmailSkipReason::NothingNew, array_values(array_diff($novelty->knownFrom, [$email->id])));

                return null;
            }

            if (! $this->ai->enabled()) {
                $this->skip($email, EmailSkipReason::NoAiProvider);

                return null;
            }

            $run = $this->open($email, $trigger, $by);

            return $this->currentRun->during($run, fn (): Run => $this->read($run, $email, $mode, $access, $novelty, $prepared));
        } finally {
            $prepared->cleanup();
        }
    }

    /**
     * @param  list<int>  $references  the mails it was read in
     */
    private function skip(Email $email, EmailSkipReason $reason, array $references = []): void
    {
        $email->forceFill(['skip_reason' => $reason, 'skip_reference_ids' => $references !== [] ? $references : null])->save();
    }

    /**
     * The run that reads it: the one that did not get through before, or a
     * new one. Documents that came with the mail move along to a new one.
     */
    private function open(Email $email, RunTrigger $trigger, ?User $by): Run
    {
        return DB::transaction(function () use ($email, $trigger, $by): Run {
            $previous = $email->readRun()->first();

            if ($previous !== null && $previous->worked_at === null && $previous->status !== RunStatus::Failed) {
                $this->ledger->begin($previous);

                return $previous;
            }

            if ($previous !== null) {
                $this->ledger->supersede($previous);
            }

            $run = $this->ledger->start(RunKind::Read, $trigger, $email, by: $by, previous: $previous);

            if ($previous !== null) {
                Run::query()
                    ->where('parent_id', $previous->id)
                    ->whereNotNull('document_version_id')
                    ->update(['parent_id' => $run->id, 'root_id' => $run->id]);
            }

            $email->forceFill(['skip_reason' => null, 'skip_reference_ids' => null])->save();
            $this->ledger->begin($run);

            return $run;
        });
    }

    private function read(Run $run, Email $email, InterpretationMode $mode, SenderAccess $access, MailReading $novelty, PreparedAttachments $prepared): Run
    {
        $learns = $access->learns();

        if (($email->attachments ?? []) !== []) {
            $this->steps->run($run, RunStepType::Attachments, fn (): array => ['attachments' => count($email->attachments ?? []), 'new' => $prepared->count()]);
        }

        // History Howy has not read is a source: short, it is read with the
        // mail; long, it is filed as a document of its own.
        [$inline, $filed] = $this->history($email, $novelty, $learns, $run);

        $thread = $this->context->for($email, $novelty);

        if ($thread->emailIds !== []) {
            $this->steps->run($run, RunStepType::Thread, fn (): array => ['emails' => count($thread->emailIds)]);
        }

        $reading = [];
        $history = $this->historyPrompt($email, $inline, $filed);
        $entities = $this->entities($run, $email, $novelty, (string) $history);

        $this->steps->run($run, RunStepType::Classify, function () use ($email, $novelty, $prepared, $history, $thread, $entities, &$reading): array {
            $reading = $this->ai->structured(
                new EmailClassifier($entities !== null),
                $this->prompt($email, $novelty, $prepared, $history, $thread, $entities),
                'mail_classify',
                $email,
            );

            return ['intent' => $reading['intent'] ?? null, 'confidence' => $reading['confidence'] ?? null];
        });

        $intent = EmailIntent::tryFrom((string) ($reading['intent'] ?? '')) ?? EmailIntent::Other;
        $language = Str::limit(strtolower(trim((string) ($reading['language'] ?? ''))), 10, '');
        $statements = $learns ? $this->statements($reading, $thread) : [];
        $drafts = $entities === null ? [] : $this->mentionReading->resolve((array) ($reading['mentions'] ?? []), $entities);
        $decisions = $this->decisions($intent, $reading, $mode, $access, $filed, $statements);

        $jobs = DB::transaction(function () use ($run, $email, $mode, $access, $intent, $language, $reading, $statements, $decisions, $thread, $filed, $prepared, $learns, $drafts, $entities): array {
            $summary = trim((string) ($reading['summary'] ?? '')) ?: null;

            EmailReading::query()->updateOrCreate(['run_id' => $run->id], [
                'email_id' => $email->id,
                'mode' => $mode,
                'sender_access' => $access,
                'intent' => $intent,
                'intent_confidence' => max(0, min(1, (float) ($reading['confidence'] ?? 0))),
                'summary' => $summary,
                'reasoning' => trim((string) ($reading['reasoning'] ?? '')) ?: null,
                'language' => $language !== '' ? $language : null,
                'context_email_ids' => $thread->emailIds !== [] ? $thread->emailIds : null,
                'decisions' => $decisions,
                'history_version_id' => $filed?->id,
            ]);

            $jobs = array_values(array_filter([
                $this->answers($decisions) ? $this->startAnswer($run, $email, $reading, $language, $drafts) : null,
                $statements !== [] ? $this->startLearning($run, $email, $statements, $drafts) : null,
            ]));

            if ($entities !== null) {
                $this->linkThread($email, $reading, $drafts);
            }

            $this->dropPrevious($run, $email, $statements !== []);

            // Whatever the mail is about, its attachments can be knowledge,
            // when Howy may learn from its sender.
            if ($learns) {
                $this->attachments->apply($email, $prepared, (array) ($reading['attachments'] ?? []), $summary, $language !== '' ? $language : null, $run);
            }

            $this->ledger->complete($run, $this->outcome($email));

            return $jobs;
        });

        // Read: from now on this text is recognised wherever it turns up. Not
        // from a sender Howy may not learn from: forwarded later by someone it
        // may, the text is still new and can be learned then. What is yet to
        // be learned from is remembered once it has been (LearnFromMail).
        if ($learns && $statements === []) {
            $this->remember($email, $novelty->unseen, $filed);
        }

        // Last: on the sync queue they run right here.
        foreach ($jobs as $job) {
            dispatch($job);
        }

        if ($run->trigger === RunTrigger::Manual && $entities !== null) {
            $this->recogniseInDocuments($run);
        }

        return $run;
    }

    /**
     * Read again, its documents that still wait are looked at again for what
     * they are about: what was written along with them has a say in that.
     */
    private function recogniseInDocuments(Run $run): void
    {
        $waiting = Run::query()
            ->current()
            ->with(['steps', 'documentVersion'])
            ->where('root_id', $run->id)
            // One this reading brought looks at that by itself.
            ->where('id', '<', $run->id)
            ->whereNotNull('document_version_id')
            ->get()
            ->filter(fn (Run $document): bool => $document->waitingStep(RunStepType::ConfirmPublish) !== null);

        foreach ($waiting as $document) {
            RecogniseInDocument::dispatch((int) $document->document_version_id, $document->id)->afterCommit();
        }
    }

    /**
     * Remember the mail's own text and the history read with it.
     *
     * @param  list<Quote>  $history
     */
    public function remember(Email $email, array $history, ?DocumentVersion $filed): void
    {
        $this->fingerprints->record($email, (string) ($email->content_text ?? $email->body_text ?? ''), FingerprintUse::Read);

        foreach ($history as $quote) {
            $this->fingerprints->record($email, $quote['text'], $filed !== null ? FingerprintUse::Document : FingerprintUse::Statements, $filed?->id);
        }
    }

    /**
     * What the mail's attachments alone came to: what came of the rest of it
     * is up to the runs it set off.
     */
    private function outcome(Email $email): RunOutcome
    {
        $decisions = $email->attachmentDecisions()->with('documentVersion')->get()->map(fn (EmailAttachment $attachment): ?AttachmentDecision => $attachment->standing());

        return match (true) {
            $decisions->contains(AttachmentDecision::New) => RunOutcome::Added,
            $decisions->contains(AttachmentDecision::Known) => RunOutcome::Duplicate,
            $decisions->contains(AttachmentDecision::Rejected) => RunOutcome::Rejected,
            default => RunOutcome::NoAction,
        };
    }

    /**
     * What follows from the mail, or not, and why.
     *
     * @param  array<string, mixed>  $reading
     * @param  list<array<string, mixed>>  $statements
     * @return list<Decision>
     */
    private function decisions(EmailIntent $intent, array $reading, InterpretationMode $mode, SenderAccess $access, ?DocumentVersion $filed, array $statements): array
    {
        // A mail can do both. A reader that does not say follows its intent.
        $asks = (bool) ($reading['asks'] ?? $intent === EmailIntent::Question);
        $tells = (bool) ($reading['tells'] ?? $intent === EmailIntent::Information);

        // Copied, a question is for the people it was put to, not for Howy;
        // nor is one from a sender Howy may not answer.
        $answer = match (true) {
            ! $asks => DecisionReason::NothingAsked,
            $mode === InterpretationMode::Copied => DecisionReason::AskedToOthers,
            ! $access->answers() => DecisionReason::SenderNotAnswered,
            default => DecisionReason::AskedToHowy,
        };

        $learn = match (true) {
            ! $tells => DecisionReason::NothingToLearn,
            ! $access->learns() => DecisionReason::SenderNotLearnedFrom,
            $statements === [] => DecisionReason::NothingToLearn,
            default => DecisionReason::TellsSomething,
        };

        return [
            ['action' => 'answer', 'taken' => $answer === DecisionReason::AskedToHowy, 'reason' => $answer->value],
            ['action' => 'learn', 'taken' => $learn === DecisionReason::TellsSomething, 'reason' => $learn->value],
            ...($filed !== null ? [['action' => 'history', 'taken' => true, 'reason' => DecisionReason::HistoryTooLong->value]] : []),
        ];
    }

    /**
     * @param  list<Decision>  $decisions
     */
    private function answers(array $decisions): bool
    {
        return $decisions[0]['taken'];
    }

    /**
     * Only what is sure narrows an answer down; a guess looks at everything
     * and says what each part is about.
     *
     * @param  array<string, mixed>  $reading
     * @param  array<string, MentionDraft|null>  $drafts
     */
    private function startAnswer(Run $run, Email $email, array $reading, string $language, array $drafts): AnswerFromMail
    {
        $answering = $this->ledger->start(RunKind::Answer, $run->trigger, $email, parent: $run);

        Answer::create([
            'run_id' => $answering->id,
            'question' => trim((string) ($reading['question'] ?? '')) ?: trim((string) $email->subject),
            'language' => $this->composer->locale($language, Tenancy::account()->locale),
            'entity_ids' => $this->sure((array) ($reading['question_about'] ?? []), $drafts) ?: null,
        ]);

        return new AnswerFromMail($answering->id);
    }

    /**
     * @param  list<array<string, mixed>>  $statements
     * @param  array<string, MentionDraft|null>  $drafts
     */
    private function startLearning(Run $run, Email $email, array $statements, array $drafts): LearnFromMail
    {
        $learning = $this->ledger->start(RunKind::Learn, $run->trigger, $email, parent: $run);
        $mentions = [];

        foreach ($statements as $position => $statement) {
            $about = $statement['about'];
            unset($statement['about']);
            $written = Statement::create(['run_id' => $learning->id, 'position' => $position, ...$statement]);

            // Only what a statement is about is written down: a name in
            // passing asks nobody anything.
            foreach ($about as $id) {
                $draft = $drafts[$id] ?? null;

                if ($draft !== null) {
                    $mentions[$id] ??= $this->mentions->record($run, $draft);
                    $this->mentions->about($mentions[$id], $written);
                }
            }
        }

        return new LearnFromMail($learning->id);
    }

    /**
     * What the mail as a whole is about, as far as that is sure. What an
     * earlier reading found makes way; what a person said stays.
     *
     * @param  array<string, mixed>  $reading
     * @param  array<string, MentionDraft|null>  $drafts
     */
    private function linkThread(Email $email, array $reading, array $drafts): void
    {
        $email->entityLinks()->whereIn('origin', [EntityOrigin::Ai, EntityOrigin::Identifier])->delete();

        $found = array_fill_keys($this->sure((array) ($reading['thread_about'] ?? []), $drafts), EntityOrigin::Ai);

        foreach ($this->candidates->certainFor($email) as $id) {
            $found[$id] = EntityOrigin::Identifier;
        }

        foreach (Entity::query()->whereKey(array_keys($found))->get() as $entity) {
            // A person said the thread is not about it.
            if (! $this->links->denied($entity->id, $email)) {
                $this->links->link($entity, $email, $found[$entity->id]);
            }
        }
    }

    /**
     * @param  array<mixed>  $ids  of mentions
     * @param  array<string, MentionDraft|null>  $drafts
     * @return list<int> the entities they certainly are
     */
    private function sure(array $ids, array $drafts): array
    {
        $entities = array_map(function (mixed $id) use ($drafts): ?int {
            $draft = is_string($id) ? ($drafts[$id] ?? null) : null;

            return $draft?->certain === true && $draft->suggestion === MentionAnswer::Existing ? $draft->entityId : null;
        }, $ids);

        return array_values(array_unique(array_filter($entities)));
    }

    /**
     * What the mail may be about, for the model to judge; null when the
     * account keeps track of nothing.
     */
    private function entities(Run $run, Email $email, MailReading $novelty, string $history): ?EntityPrompt
    {
        $text = trim($email->subject."\n".($email->content_text ?? $email->body_text ?? $email->snippet)."\n".$history
            ."\n".implode("\n", array_map(fn (array $attachment): string => (string) $attachment['filename'], $email->attachments ?? [])));

        $prompt = EntityPrompt::for(fn (): array => $this->candidates->forMail($email, $text), $text);

        if ($prompt !== null) {
            $this->steps->run($run, RunStepType::Entities, fn (): array => ['candidates' => count($prompt->candidates)]);
        }

        return $prompt;
    }

    /**
     * What an earlier reading of this mail set off makes way. What it
     * learned stays until something is learned in its place (LearnStatements),
     * unless nothing is to be learned any more.
     */
    private function dropPrevious(Run $run, Email $email, bool $learns): void
    {
        $previous = Run::query()
            ->where('email_id', $email->id)
            ->whereIn('kind', [RunKind::Answer, RunKind::Learn])
            ->where('parent_id', '!=', $run->id)
            ->current()
            ->get();

        foreach ($previous as $item) {
            if ($item->kind === RunKind::Answer) {
                $this->ledger->supersede($item);
            } elseif (! $learns) {
                $this->learning->withdraw($item);
            }
        }
    }

    /**
     * What to do with history Howy has not read: read it with the mail when
     * it is short, file it as a document when it (or the mail itself) is too
     * long to read as a mail. From a sender Howy may not learn from nothing is
     * filed: short history is only context, long history is left out.
     *
     * @return array{0: list<Quote>, 1: DocumentVersion|null}
     */
    private function history(Email $email, MailReading $novelty, bool $learns, Run $run): array
    {
        $length = array_sum(array_map(fn (array $quote): int => mb_strlen($quote['text']), $novelty->unseen));
        $longBody = mb_strlen((string) ($email->content_text ?? $email->body_text ?? '')) > (int) config('knowledge.mail.document_min_chars');

        if ($length > (int) config('knowledge.mail.history_inline_chars') || $longBody) {
            return $learns ? [[], $this->threads->write($email, $novelty->unseen, $longBody, null, $run)] : [[], null];
        }

        return [$novelty->unseen, null];
    }

    /**
     * @param  list<Quote>  $inline
     */
    private function historyPrompt(Email $email, array $inline, ?DocumentVersion $filed): ?string
    {
        if ($filed !== null) {
            return "<history filed=\"document\">\nThe earlier messages of this thread that you have not read are filed as a separate document.\n</history>";
        }

        if ($inline === []) {
            return null;
        }

        $forward = preg_match('/^\s*(?:fwd?|fw|doorst|wg|tr|rv)\s*:/iu', (string) $email->subject) === 1
            || collect($inline)->contains(fn (array $quote): bool => $quote['forwarded'] ?? false);
        $tag = $forward ? 'forwarded' : 'history';

        // Oldest first, with the sender's name and the date only.
        $messages = array_map(fn (array $quote): string => '<message from="'.e($quote['name'] ?? '').'"'.($quote['date'] !== null ? ' date="'.substr($quote['date'], 0, 10).'"' : '').">\n"
            .$this->mask(trim($quote['text']))."\n</message>", array_reverse($inline));

        return "<{$tag}>\n".implode("\n", $messages)."\n</{$tag}>";
    }

    /**
     * The same message (by its Message-ID), already read through another of
     * the account's mailboxes in at least the role it has here, and with at
     * least what Howy may do with its sender here: copied twice is read once,
     * but a question addressed here is still answered, and what may be
     * learned here is not lost to a mailbox that could only answer it.
     */
    private function readElsewhere(Email $email, InterpretationMode $mode, SenderAccess $access): ?Email
    {
        if ($email->message_id_header === null) {
            return null;
        }

        return Email::query()
            ->where('message_id_header', $email->message_id_header)
            ->where('mailbox_id', '!=', $email->mailbox_id)
            ->whereHas('runs', fn (Builder $runs) => $runs
                ->where('kind', RunKind::Read)
                ->whereNotNull('worked_at')
                ->where('status', '!=', RunStatus::Failed)
                ->whereHas('reading', fn (Builder $reading) => $reading
                    ->whereIn('sender_access', $access->coveredBy())
                    ->when($mode === InterpretationMode::Addressed, fn (Builder $reading) => $reading->where('mode', InterpretationMode::Addressed))))
            ->first();
    }

    /**
     * A new mail written to Howy itself, not a reply or a forward: whoever
     * asks again deserves an answer again.
     */
    private function isDirect(Email $email, InterpretationMode $mode): bool
    {
        return $mode === InterpretationMode::Addressed
            && $email->in_reply_to === null
            && ($email->quotes ?? []) === [];
    }

    /**
     * What the mail tells, as statements to learn from. One that corrects an
     * earlier statement of the thread says which.
     *
     * @param  array<string, mixed>  $reading
     * @return list<array<string, mixed>>
     */
    private function statements(array $reading, ThreadReading $thread): array
    {
        if (($reading['tells'] ?? true) === false || (! isset($reading['tells']) && ($reading['intent'] ?? null) !== EmailIntent::Information->value)) {
            return [];
        }

        $statements = [];

        foreach ((array) ($reading['statements'] ?? []) as $statement) {
            $text = is_array($statement) ? trim((string) ($statement['statement'] ?? '')) : '';
            $hash = FactWriter::hash($text);

            if ($text === '' || isset($statements[$hash])) {
                continue;
            }

            $subject = mb_strtolower(trim((string) ($statement['subject'] ?? '')));
            $validFrom = $statement['valid_from'] ?? null;
            $flag = trim((string) ($statement['flag'] ?? ''));
            $corrects = $thread->statements[(string) ($statement['corrects'] ?? '')] ?? null;

            $statements[$hash] = [
                'statement' => $text,
                'content_hash' => $hash,
                'subject' => $subject !== '' ? Str::limit($subject, 250, '') : null,
                'flag' => $flag !== '' ? $flag : null,
                'from_history' => (bool) ($statement['from_history'] ?? false),
                'valid_from' => is_string($validFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) === 1 && strtotime($validFrom) !== false ? $validFrom : null,
                'corrects_id' => $corrects?->id,
                'about' => array_values(array_unique(array_filter((array) ($statement['about'] ?? []), 'is_string'))),
            ];
        }

        return array_values($statements);
    }

    /**
     * The mail as the model sees it: subject, new text and the conversation
     * before it. No envelope beyond whether it was written to the mailbox
     * alone, and addresses in the text are masked, as AiGateway promises.
     */
    private function prompt(Email $email, MailReading $novelty, PreparedAttachments $prepared, ?string $history, ThreadReading $thread, ?EntityPrompt $entities): string
    {
        // What it says that was read before is left out, marked […].
        $text = $novelty->remaining > 0 ? $novelty->text : ($email->content_text ?? $email->body_text ?? $email->snippet ?? '');
        $prompt = 'Knowledge base language: '.KnowledgeLanguage::locale()->label().' ('.KnowledgeLanguage::locale()->value.")\n"
            .($this->eligibility->writtenToAlone($email, $email->mailbox) ? "Written to: the knowledge mailbox alone\n" : '')
            .($entities !== null && ($email->sent_at ?? $email->received_at) !== null ? 'Date: '.($email->sent_at ?? $email->received_at)->toDateString()."\n" : '')
            ."\n<subject>\n".trim((string) $email->subject)."\n</subject>\n\n<mail>\n".Str::limit(trim($this->mask($text)), self::MAX_PROMPT_CHARS)."\n</mail>";

        $about = $this->profiles->text();
        $attachments = $this->attachments->prompt($email, $prepared);

        return implode("\n\n", array_filter([
            $prompt,
            $about === null ? null : "<knowledge_base>\n".$this->mask($about)."\n</knowledge_base>",
            $entities?->blocks(),
            $attachments,
            $history,
            $thread->thread === null ? null : "<thread>\n".$this->mask($thread->thread)."\n</thread>",
            $thread->earlier === null ? null : "<earlier>\n".$this->mask($thread->earlier)."\n</earlier>",
        ]));
    }

    private function mask(string $text): string
    {
        return (string) preg_replace('/[^\s<>@]+@[^\s<>@]+\.[a-z]{2,}/i', '[email]', $text);
    }
}
