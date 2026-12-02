<?php

namespace Tests\Support;

use App\Enums\AttachmentDecision;
use App\Enums\EmailIntent;
use App\Enums\EmailSkipReason;
use App\Enums\InterpretationMode;
use App\Enums\OutboundMailKind;
use App\Enums\ReplyStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\SenderAccess;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\Statement;

/**
 * Everything Howy made of one mail, across its runs, for tests to assert on.
 */
final readonly class Interpreted
{
    public ?Run $run;

    public ?EmailSkipReason $skip_reason;

    public ?InterpretationMode $mode;

    public ?SenderAccess $sender_access;

    public ?EmailIntent $intent;

    public ?float $intent_confidence;

    public ?RunOutcome $outcome;

    public ?string $summary;

    public ?string $language;

    public ?int $answer_id;

    public ?string $question;

    public ?string $answer;

    public ?float $answer_confidence;

    public ?string $answer_gaps;

    /** @var list<array<string, mixed>> */
    public array $citations;

    /** @var list<array<string, mixed>> */
    public array $statements;

    /** @var list<Statement> */
    public array $statementModels;

    public bool $needs_review;

    public ReplyStatus $reply_status;

    public ?string $reply_text;

    /** @var list<string> */
    public array $reply_recipients;

    public ?string $reply_provider_message_id;

    public ?string $error;

    /** @var list<AttachmentDecision|null> */
    public array $attachments;

    public function __construct(public Email $email)
    {
        $email = $email->fresh(['readRun.reading', 'answerRun.answer', 'learnRun.statements']) ?? $email;
        $reply = OutboundMail::query()
            ->where('email_id', $email->id)
            ->whereIn('kind', [OutboundMailKind::Answer, OutboundMailKind::NotFound, OutboundMailKind::Conflict])
            ->latest('id')
            ->first();
        $reading = $email->readRun?->reading;
        $answer = $email->answerRun?->answer;
        $statements = $email->learnRun->statements ?? collect();

        $this->run = $email->readRun;
        $this->skip_reason = $email->skip_reason;
        $this->mode = $reading?->mode;
        $this->sender_access = $reading?->sender_access;
        $this->intent = $reading?->intent;
        $this->intent_confidence = $reading?->intent_confidence;
        $this->outcome = $email->readRun->outcome ?? null;
        $this->summary = $reading?->summary;
        $this->language = $reading?->language;
        $this->answer_id = $answer?->id;
        $this->question = $answer?->question;
        $this->answer = $answer?->answer;
        $this->answer_confidence = $answer?->confidence;
        $this->answer_gaps = $answer?->gaps;
        $this->citations = $answer->citations ?? [];
        $this->statementModels = array_values($statements->all());
        $this->statements = array_map(fn (Statement $statement): array => [
            'statement' => $statement->statement,
            'subject' => $statement->subject,
            'verdict' => $statement->verdict?->value,
            'fact_id' => $statement->fact_id,
            'existing_fact_id' => $statement->existing_fact_id,
            'existing_statement' => $statement->existing_statement,
            'explanation' => $statement->explanation,
            'flag' => $statement->flag,
            'from_history' => $statement->from_history,
            'review' => $statement->review?->value,
            'reviewed_by' => $statement->reviewed_by_user_id,
            'reviewed_at' => $statement->reviewed_at,
            'by_sender' => $statement->by_sender,
        ], $this->statementModels);
        $this->needs_review = $statements->contains(fn (Statement $statement): bool => $statement->isPending() || $statement->hasOpenRequest());
        $this->reply_status = ReplyStatus::of($reply);
        $this->reply_text = $reply?->text;
        $this->reply_recipients = $reply === null ? [] : array_values(array_filter([$reply->recipient, ...($reply->cc ?? [])]));
        $this->reply_provider_message_id = $reply?->provider_message_id;
        $this->error = $email->readRun->error ?? null;
        $this->attachments = array_values($email->attachmentDecisions()->get()->map(fn (EmailAttachment $attachment): ?AttachmentDecision => $attachment->decision)->all());
    }

    /**
     * Read, whatever came of it.
     */
    public function wasRead(): bool
    {
        return $this->run?->worked_at !== null && $this->run->status !== RunStatus::Failed;
    }
}
