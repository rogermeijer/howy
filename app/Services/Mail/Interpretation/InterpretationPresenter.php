<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\DecisionReason;
use App\Enums\EmailIntent;
use App\Enums\EmailSkipReason;
use App\Enums\InterpretationMode;
use App\Enums\OutboundMailKind;
use App\Enums\ReplyStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Models\Answer;
use App\Models\Email;
use App\Models\EmailReading;
use App\Models\KnowledgeFact;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Runs\RunPresenter;
use Illuminate\Database\Eloquent\Collection;

/**
 * What Howy did with a mail, as its pages show it: why it was left alone, or
 * how it was read and the runs that followed.
 *
 * @phpstan-import-type Citation from Answer
 */
class InterpretationPresenter
{
    public function __construct(private readonly RunPresenter $runs) {}

    /**
     * What brief() needs loaded.
     *
     * @return list<string>
     */
    public static function briefLoads(): array
    {
        return ['readRun.reading', 'answerRun.answer'];
    }

    /**
     * The short form for a list row; null for a mail Howy had nothing to do
     * with.
     *
     * @return array<string, mixed>|null
     */
    public function brief(Email $email): ?array
    {
        $run = $email->readRun;
        $answer = $email->answerRun?->answer;

        if ($run === null) {
            return $this->unread($email);
        }

        return [
            'status' => $run->status->value,
            'statusLabel' => $run->status->label(),
            'intent' => $run->reading?->intent?->value,
            'intentLabel' => $run->reading?->intent?->label(),
            'outcome' => $run->outcome?->value,
            'outcomeLabel' => $run->outcome?->label(),
            // How whoever asked rated the answer, from the links under it.
            'rating' => $answer?->rating?->value,
            'ratingLabel' => $answer?->rating?->label(),
        ];
    }

    /**
     * Not read: why, or that it will be.
     *
     * @return array<string, mixed>|null
     */
    private function unread(Email $email): ?array
    {
        $reason = $email->skip_reason;

        if (in_array($reason, [EmailSkipReason::OwnMail, EmailSkipReason::Automated, EmailSkipReason::NotRead], true)
            || ($reason === null && ! $email->awaitsReading())) {
            return null;
        }

        // Only a repeat of what is known: as good as read.
        $known = $reason === EmailSkipReason::NothingNew;

        return [
            'status' => $reason === null ? RunStatus::Queued->value : ($known ? RunStatus::Done->value : 'skipped'),
            'statusLabel' => $reason === null ? RunStatus::Queued->label() : ($known ? RunStatus::Done->label() : (string) __('Skipped')),
            'intent' => null,
            'intentLabel' => null,
            'outcome' => $known ? RunOutcome::Duplicate->value : null,
            'outcomeLabel' => $known ? RunOutcome::Duplicate->label() : null,
            'rating' => null,
            'ratingLabel' => null,
        ];
    }

    /**
     * Everything Howy did with it.
     *
     * @return array<string, mixed>|null
     */
    public function full(Email $email): ?array
    {
        $brief = $this->brief($email);

        if ($brief === null) {
            return null;
        }

        $run = $email->readRun;
        $reading = $run?->reading;
        $answer = $email->answerRun?->answer;
        $reply = $this->reply($email);

        return [
            ...$brief,
            'mode' => $reading?->mode->value,
            'modeLabel' => $reading?->mode->label(),
            'senderAccess' => $reading?->sender_access->value,
            'senderAccessLabel' => $reading?->sender_access->label(),
            'note' => $reading === null ? null : $this->note($reading),
            'confidence' => $reading?->intent_confidence,
            'answerConfidence' => $answer?->confidence,
            'answerGaps' => $answer?->gaps,
            'summary' => $reading->summary ?? ($email->skip_reason === EmailSkipReason::NothingNew ? EmailSkipReason::NothingNew->label() : null),
            'question' => $answer?->question,
            'answer' => $answer?->answer,
            'citations' => array_map($this->citation(...), $answer->citations ?? $this->readBefore($email)),
            'statements' => $this->statements($email->learnRun),
            'decisions' => array_map(fn (array $decision): array => [
                ...$decision,
                'reasonLabel' => DecisionReason::tryFrom($decision['reason'])?->label() ?? $decision['reason'],
            ], $reading->decisions ?? []),
            // Earlier mails of the thread that were read along.
            'context' => $this->emails($reading->context_email_ids ?? []),
            'replyStatus' => ReplyStatus::of($reply)->value,
            'replyStatusLabel' => ReplyStatus::of($reply)->label(),
            'replyText' => $reply?->text,
            'replyRecipients' => $reply === null ? [] : array_values(array_filter([$reply->recipient, ...($reply->cc ?? [])])),
            'repliedAt' => $reply?->sent_at?->toIso8601String(),
            'ratingNote' => $answer?->rating_note,
            'ratedAt' => $answer?->rated_at?->toIso8601String(),
            'error' => $this->error($email),
            'processedAt' => ($run->worked_at ?? null)?->toIso8601String(),
            'runs' => $this->runsOf($email),
        ];
    }

    /**
     * The runs of a mail: its reading, what that set off and the documents
     * that came with it. What an earlier reading learned still stands until
     * something takes its place, so it shows as well.
     *
     * @return list<array<string, mixed>>
     */
    private function runsOf(Email $email): array
    {
        $read = $email->readRun;

        if ($read === null) {
            return [];
        }

        $runs = Run::query()
            ->with(RunPresenter::loads())
            ->current()
            ->where(fn ($query) => $query
                ->whereKey($read->id)
                ->orWhere('root_id', $read->id)
                ->orWhere('email_id', $email->id))
            ->orderBy('id')
            ->get();

        return array_values($runs->map(fn (Run $run): array => $this->runs->run($run))->all());
    }

    /**
     * The latest reply in its thread, of those this mail was answered with.
     */
    private function reply(Email $email): ?OutboundMail
    {
        return OutboundMail::query()
            ->where('email_id', $email->id)
            ->whereIn('kind', [OutboundMailKind::Answer, OutboundMailKind::NotFound, OutboundMailKind::Conflict])
            ->latest('id')
            ->first();
    }

    private function error(Email $email): ?string
    {
        if ($email->readRun === null) {
            return match ($email->skip_reason) {
                null, EmailSkipReason::NothingNew => null,
                EmailSkipReason::ReadElsewhere => $this->readElsewhere($email),
                default => $email->skip_reason->label(),
            };
        }

        return $email->readRun->error ?? $email->answerRun->error ?? $email->learnRun?->error;
    }

    private function readElsewhere(Email $email): string
    {
        $twin = Email::query()->with('mailbox')->whereKey($email->skip_reference_ids ?? [])->first();

        return $twin?->mailbox === null
            ? EmailSkipReason::ReadElsewhere->label()
            : (string) __('This mail was already read through :mailbox.', ['mailbox' => $twin->mailbox->email_address]);
    }

    /**
     * Where a mail with nothing new in it was read first.
     *
     * @return list<Citation>
     */
    private function readBefore(Email $email): array
    {
        return array_map(
            fn (array $known): array => ['type' => 'email', 'id' => $known['id'], 'title' => (string) $known['subject'], 'section_id' => null, 'heading_path' => null, 'page' => null],
            $email->readRun === null && $email->skip_reason === EmailSkipReason::NothingNew ? $this->emails($email->skip_reference_ids ?? []) : [],
        );
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{id: int, subject: string|null}>
     */
    private function emails(array $ids): array
    {
        return $ids === [] ? [] : array_values(Email::query()
            ->whereKey($ids)
            ->orderBy('received_at')
            ->get(['id', 'subject'])
            ->map(fn (Email $email): array => ['id' => $email->id, 'subject' => $email->subject])
            ->all());
    }

    /**
     * Why nothing followed a mail Howy read, when the mailbox's rules for its
     * sender are the reason.
     */
    private function note(EmailReading $reading): ?string
    {
        return match (true) {
            $reading->intent === EmailIntent::Question
                && $reading->mode === InterpretationMode::Addressed
                && ! $reading->sender_access->answers() => (string) __('Not answered: Howy only learns from this sender.'),
            $reading->intent === EmailIntent::Information
                && ! $reading->sender_access->learns() => (string) __('Not learned: Howy only answers this sender.'),
            default => null,
        };
    }

    /**
     * Every statement with its verdict, where the fact it was held against
     * comes from, and who decided on it.
     *
     * @return list<array<string, mixed>>
     */
    public function statements(?Run $run): array
    {
        if ($run === null) {
            return [];
        }

        $statements = $run->statements()->with(['reviewer', 'corrects', 'run'])->whereNotNull('verdict')->get();
        $existing = $this->existingSources($statements);

        return array_values($statements->map(fn (Statement $statement): array => [
            'id' => $statement->id,
            'statement' => $statement->statement,
            'verdict' => $statement->verdict?->value,
            'factId' => $statement->fact_id,
            'existingStatement' => $statement->existing_statement,
            'existingSource' => $statement->existing_fact_id !== null ? ($existing[$statement->existing_fact_id] ?? null) : null,
            'explanation' => $statement->explanation,
            'flag' => $statement->flag,
            'fromHistory' => $statement->from_history,
            // The earlier statement of the thread it takes the place of.
            'corrects' => $statement->corrects?->statement,
            'review' => $statement->review?->value,
            'reviewedBy' => $statement->reviewer?->name,
            'reviewedAt' => $statement->reviewed_at?->toIso8601String(),
            // Taken back by whoever sent the mail, from the page linked in Saved! (04).
            'bySender' => $statement->by_sender,
            'senderRequest' => $statement->sender_requested_at === null ? null : [
                'choice' => $statement->sender_choice,
                'correction' => $statement->sender_correction,
                'at' => $statement->sender_requested_at->toIso8601String(),
                'handled' => $statement->sender_handled_at !== null,
            ],
        ])->all());
    }

    /**
     * @param  Citation  $citation
     * @return array{type: string, id: int, title: string, sectionId: int|null, headingPath: string|null, page: int|null}
     */
    private function citation(array $citation): array
    {
        return [
            'type' => $citation['type'],
            'id' => $citation['id'],
            'title' => $citation['title'],
            'sectionId' => $citation['section_id'],
            'headingPath' => $citation['heading_path'],
            'page' => $citation['page'],
        ];
    }

    /**
     * Where each fact a statement was compared with comes from, by fact id.
     * Facts deleted since (a document removed) simply have no source.
     *
     * @param  Collection<int, Statement>  $statements
     * @return array<int, array{type: string, id: int, title: string, sectionId: int|null, headingPath: string|null, page: int|null}>
     */
    private function existingSources(Collection $statements): array
    {
        $ids = $statements->pluck('existing_fact_id')->filter();

        if ($ids->isEmpty()) {
            return [];
        }

        $facts = KnowledgeFact::query()->with(['document', 'section'])->whereKey($ids)->get();
        $subjects = Email::query()->whereKey($facts->where('source_type', 'email')->pluck('source_id')->all())->pluck('subject', 'id');
        $sources = [];

        foreach ($facts as $fact) {
            $sources[$fact->id] = $fact->source_type === 'email'
                ? ['type' => 'email', 'id' => $fact->source_id, 'title' => (string) ($subjects[$fact->source_id] ?? ''), 'sectionId' => null, 'headingPath' => null, 'page' => null]
                : ['type' => 'document', 'id' => (int) $fact->document_id, 'title' => $fact->documentTitle(), 'sectionId' => $fact->section_id, 'headingPath' => $fact->section?->heading_path, 'page' => $fact->page_from];
        }

        return $sources;
    }
}
