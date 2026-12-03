<?php

namespace App\Services\Mail\Interpretation;

use App\Enums\DecisionReason;
use App\Enums\EmailSkipReason;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Models\Answer;
use App\Models\Email;
use App\Models\EmailReading;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use Illuminate\Database\Eloquent\Collection;

/**
 * What Howy did with a mail, as its pages show it: why it was left alone, or
 * how it was read and the runs that followed.
 *
 * @phpstan-import-type Citation from Answer
 */
class InterpretationPresenter
{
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
     * Why Howy left a mail alone, and where it was read already; null when it
     * was read, is to be read or never was Howy's to read.
     *
     * @return array{label: string, emails: list<array{id: int, subject: string|null}>}|null
     */
    public function leftAlone(Email $email): ?array
    {
        $reason = $email->skip_reason;

        if ($email->readRun !== null || $reason === null || in_array($reason, [EmailSkipReason::OwnMail, EmailSkipReason::Automated, EmailSkipReason::NotRead], true)) {
            return null;
        }

        return [
            'label' => $reason === EmailSkipReason::ReadElsewhere ? $this->readElsewhere($email) : $reason->label(),
            'emails' => $reason === EmailSkipReason::NothingNew ? $this->emails($email->skip_reference_ids ?? []) : [],
        ];
    }

    /**
     * What followed from a reading or not, with why.
     *
     * @return list<array<string, mixed>>
     */
    public function decisions(EmailReading $reading): array
    {
        return array_map(fn (array $decision): array => [
            ...$decision,
            'reasonLabel' => DecisionReason::tryFrom($decision['reason'])?->label() ?? $decision['reason'],
        ], $reading->decisions ?? []);
    }

    private function readElsewhere(Email $email): string
    {
        $twin = Email::query()->with('mailbox')->whereKey($email->skip_reference_ids ?? [])->first();

        return $twin?->mailbox === null
            ? EmailSkipReason::ReadElsewhere->label()
            : (string) __('This mail was already read through :mailbox.', ['mailbox' => $twin->mailbox->email_address]);
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{id: int, subject: string|null}>
     */
    public function emails(array $ids): array
    {
        return $ids === [] ? [] : array_values(Email::query()
            ->whereKey($ids)
            ->orderBy('received_at')
            ->get(['id', 'subject'])
            ->map(fn (Email $email): array => ['id' => $email->id, 'subject' => $email->subject])
            ->all());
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
     * @return array{type: string, id: int, title: string, sectionId: int|null, headingPath: string|null, page: int|null, about: list<string>}
     */
    public function citation(array $citation): array
    {
        return [
            'type' => $citation['type'],
            'id' => $citation['id'],
            'title' => $citation['title'],
            'sectionId' => $citation['section_id'],
            'headingPath' => $citation['heading_path'],
            'page' => $citation['page'],
            'about' => $citation['about'] ?? [],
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
