<?php

namespace App\Services\Runs;

use App\Enums\AttachmentDecision;
use App\Enums\Locale;
use App\Enums\ReplyStatus;
use App\Models\AiUsageRecord;
use App\Models\Answer;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\EmailReading;
use App\Models\Entity;
use App\Models\KnowledgeFact;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Mail\MailAttachments;
use App\Support\FileName;
use Illuminate\Support\Str;

/**
 * What a run decided, on what grounds, and what came of it: everything behind
 * its steps, for the activity page.
 *
 * @phpstan-import-type Citation from Answer
 */
class RunDetails
{
    /** Enough to see what a mail was about; the mail itself is a click away. */
    private const int MAX_MAIL_CHARS = 1500;

    /** Contradictions listed for a document; its page lists them all. */
    private const int MAX_CONFLICTS = 20;

    public function __construct(
        private readonly InterpretationPresenter $interpretation,
        private readonly MailAttachments $attachments,
    ) {}

    /**
     * @param  bool  $withCalls  the model calls, for super-admins only
     * @return array<string, mixed>
     */
    public function of(Run $run, bool $withCalls = false): array
    {
        return [
            'reading' => $run->reading === null ? null : $this->reading($run, $run->reading),
            'answer' => $run->answer === null ? null : $this->answer($run->answer),
            'statements' => $run->learnsFromText() ? $this->interpretation->statements($run) : [],
            'document' => $run->documentVersion === null ? null : $this->document($run, $run->documentVersion),
            'reply' => $this->reply($run),
            'calls' => $withCalls ? $this->calls($run) : [],
        ];
    }

    /**
     * The mail, how it was read, and why that led to what followed.
     *
     * @return array<string, mixed>
     */
    private function reading(Run $run, EmailReading $reading): array
    {
        $email = $run->email;

        return [
            'from' => $email === null ? null : ($email->from_name ?? $email->from_email),
            'receivedAt' => $email?->received_at?->toIso8601String(),
            'text' => $email === null ? null : (Str::limit(trim((string) ($email->content_text ?? $email->body_text ?? $email->snippet)), self::MAX_MAIL_CHARS) ?: null),
            'intent' => $reading->intent?->value,
            'intentLabel' => $reading->intent?->label(),
            'confidence' => $reading->intent_confidence,
            'modeLabel' => $reading->mode->label(),
            'senderAccessLabel' => $reading->sender_access->label(),
            'language' => $this->language($reading->language),
            'summary' => $reading->summary,
            'reasoning' => $reading->reasoning,
            'decisions' => $this->interpretation->decisions($reading),
            'context' => $this->interpretation->emails($reading->context_email_ids ?? []),
            // Decided once per mail, so only what stands now shows them.
            'attachments' => $email === null || $run->isSuperseded() ? [] : $this->attachments($email),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function attachments(Email $email): array
    {
        $attachments = [];

        foreach ($this->attachments->decisions($email) as $index => $decision) {
            $attachments[] = $this->attachment($email, $index, $decision);
        }

        return $attachments;
    }

    /**
     * @return array<string, mixed>
     */
    private function attachment(Email $email, int $index, EmailAttachment $decision): array
    {
        $version = $decision->documentVersion;
        $unapproved = $decision->standing() === AttachmentDecision::Known && $version?->isApproved() === false;

        return [
            'index' => $index,
            'filename' => FileName::clean($email->attachments[$index]['filename'] ?? ''),
            'decision' => $decision->standing()?->value,
            'decisionLabel' => $unapproved ? __('Known, not approved yet') : $decision->standing()?->label(),
            'reason' => $decision->reason,
            'documentId' => $version?->document_id,
            // Known, but not in the knowledge base.
            'unapproved' => $unapproved,
            'emailId' => $email->id,
            // Who kept it out, or why Howy did.
            'keptOut' => $version?->keptOut(),
            'canAdd' => $version?->isRejected() === true && $email->canFetch($email->attachments[$index] ?? null),
        ];
    }

    /**
     * The question, the answer, and what it was and was not based on.
     *
     * @return array<string, mixed>
     */
    private function answer(Answer $answer): array
    {
        $cited = $answer->citations ?? [];
        $places = array_map($this->place(...), $cited);

        return [
            'question' => $answer->question,
            'answer' => $answer->answer,
            'language' => $this->language($answer->language),
            // What it was answered for; none is everything.
            'about' => array_values(Entity::query()->whereKey($answer->entity_ids ?? [])->orderBy('id')->get(['id', 'name'])->map(fn (Entity $entity): array => ['id' => $entity->id, 'name' => $entity->name])->all()),
            'confidence' => $answer->confidence,
            // From here on an answer is sent.
            'minConfidence' => (float) config('knowledge.mail.answer_min_confidence'),
            'gaps' => $answer->gaps,
            'reasoning' => $answer->reasoning,
            'citations' => array_map($this->interpretation->citation(...), $cited),
            // Null for an answer from before this was kept.
            'leftOut' => $answer->considered === null ? null : array_values(array_map(
                $this->interpretation->citation(...),
                array_filter($answer->considered, fn (array $source): bool => ! in_array($this->place($source), $places, true)),
            )),
            'rating' => $answer->rating?->value,
            'ratingLabel' => $answer->rating?->label(),
            'ratingNote' => $answer->rating_note,
            'ratedAt' => $answer->rated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Citation  $citation
     */
    private function place(array $citation): string
    {
        return $citation['type'].':'.$citation['id'].':'.($citation['section_id'] ?? '');
    }

    /**
     * What a document brought. Its content belongs to the version, not to one
     * of the times it was processed, so only the run that stands shows it.
     *
     * @return array<string, mixed>|null
     */
    private function document(Run $run, DocumentVersion $version): ?array
    {
        if ($run->isSuperseded()) {
            return null;
        }

        $facts = KnowledgeFact::query()->where('document_version_id', $version->id);

        return [
            'summary' => $version->summary?->text,
            'misfit' => $version->misfit(),
            'pages' => $version->page_count,
            'sections' => $version->sections()->count(),
            'facts' => (clone $facts)->count(),
            'conflicts' => array_values((clone $facts)
                ->with('relatedFact')
                ->where('review_verdict', 'conflict')
                ->orderBy('id')
                ->limit(self::MAX_CONFLICTS)
                ->get()
                ->map(fn (KnowledgeFact $fact): array => [
                    'id' => $fact->id,
                    'statement' => $fact->statement,
                    'existing' => $fact->relatedFact?->statement,
                    'explanation' => $fact->review_explanation,
                ])->all()),
        ];
    }

    /**
     * The mail it led to, in the thread.
     *
     * @return array<string, mixed>|null
     */
    private function reply(Run $run): ?array
    {
        $reply = OutboundMail::query()->where('run_id', $run->id)->latest('id')->first();

        if ($reply === null) {
            return null;
        }

        return [
            'status' => ReplyStatus::of($reply)->value,
            'statusLabel' => ReplyStatus::of($reply)->label(),
            'skipReason' => $reply->skip_reason?->label(),
            'error' => $reply->error,
            'recipients' => array_values(array_filter([$reply->recipient, ...($reply->cc ?? [])])),
            'sentAt' => $reply->sent_at?->toIso8601String(),
            'text' => $reply->text,
        ];
    }

    /**
     * The model calls it made, taken together per step: a document makes a
     * lot of the same.
     *
     * @return list<array<string, mixed>>
     */
    private function calls(Run $run): array
    {
        return array_values(AiUsageRecord::query()
            ->where('run_id', $run->id)
            ->toBase()
            ->select(['step', 'model'])
            ->selectRaw('min(id) as first_id, count(*) as calls')
            ->selectRaw('count(*) filter (where status = ?) as failed', [AiUsageRecord::FAILED])
            ->selectRaw('sum(input_tokens) as input, sum(output_tokens) as output, sum(estimated_cost_micros) as cost, sum(latency_ms) as latency')
            ->groupBy('step', 'model')
            ->orderBy('first_id')
            ->get()
            ->map(fn (object $row): array => [
                // Its own page in the super-admins' log, when there is one to show.
                'id' => (int) $row->calls === 1 ? (int) $row->first_id : null,
                'step' => $row->step,
                'label' => $this->callLabel((string) $row->step),
                'model' => $row->model,
                'calls' => (int) $row->calls,
                'failed' => (int) $row->failed,
                'inputTokens' => (int) $row->input,
                'outputTokens' => (int) $row->output,
                'costMicros' => (int) $row->cost,
                'latencyMs' => $row->latency === null ? null : (int) $row->latency,
            ])->all());
    }

    private function callLabel(string $step): string
    {
        return match ($step) {
            'mail_classify' => __('Reading the email'),
            'mail_answer' => __('Wording the answer'),
            'mail_conflicts', 'fact_conflicts' => __('Comparing with known facts'),
            'search' => __('Searching the knowledge base'),
            'embed' => __('Indexing'),
            'context' => __('Writing context lines'),
            'summary', 'facts' => __('Summaries and facts'),
            'topics', 'topic_summary' => __('Folders'),
            'entity_link', 'entity_match', 'entity_summary', 'entity_backfill' => __('What it is about'),
            'extraction_fallback' => __('Reading scanned pages'),
            'image_read' => __('Reading the image'),
            'document_fit' => __('Judging whether it belongs here'),
            'translate' => __('Translating'),
            default => $step,
        };
    }

    private function language(?string $code): ?string
    {
        return $code === null ? null : (Locale::tryFrom($code)?->label() ?? $code);
    }
}
