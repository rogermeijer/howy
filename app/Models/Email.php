<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AccountTopic;
use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Events\AccountChanged;
use Database\Factories\EmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One message, stored as it arrived from the mailbox provider. What Howy does
 * with it is a Run; why it did not read it is the reason to skip it.
 *
 * A quote is one earlier message the mail carries along: quoted under a reply,
 * or forwarded (inline, or attached as a message of its own).
 *
 * @phpstan-type Quote array{name: string|null, email: string|null, date: string|null, date_text: string|null, text: string, message_id?: string|null, forwarded?: bool}
 *
 * An attachment as the mail carried it. What became of it is an EmailAttachment
 * at the same position.
 * @phpstan-type Attachment array{filename: string, mime_type: string, size: int, attachment_id: string|null, part_id?: string|null, content_id?: string|null, is_inline?: bool}
 *
 * @property int $id
 * @property int $account_id
 * @property int|null $mailbox_id
 * @property int|null $colleague_id who sent it, when they are a colleague
 * @property int|null $outbound_mail_id the mail of Howy's it replies to
 * @property int|null $sent_mail_id the mail of Howy's it is
 * @property string $provider_message_id
 * @property string|null $provider_thread_id
 * @property string|null $message_id_header
 * @property string|null $in_reply_to
 * @property list<array{name: string, value: string}>|null $headers
 * @property string|null $subject
 * @property string|null $from_name
 * @property string|null $from_email
 * @property list<array{name: string|null, email: string}>|null $to
 * @property list<array{name: string|null, email: string}>|null $cc
 * @property Carbon|null $sent_at
 * @property Carbon|null $received_at
 * @property string|null $snippet
 * @property string|null $body_text
 * @property string|null $body_html
 * @property string|null $content_html
 * @property string|null $content_text
 * @property list<Quote>|null $quotes
 * @property string|null $content_hash
 * @property list<string>|null $label_ids
 * @property list<Attachment>|null $attachments
 * @property bool $has_attachments
 * @property EmailSource $source
 * @property int|null $imported_by_user_id
 * @property EmailSkipReason|null $skip_reason why Howy did not read it
 * @property list<int>|null $skip_reference_ids the mails it was read in already
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Mailbox|null $mailbox
 * @property-read Colleague|null $colleague
 * @property-read OutboundMail|null $outboundMail
 * @property-read OutboundMail|null $sentMail
 * @property-read Collection<int, Run> $runs
 * @property-read Run|null $readRun
 * @property-read Run|null $answerRun
 * @property-read Run|null $learnRun
 * @property-read Collection<int, EmailAttachment> $attachmentDecisions
 * @property-read Collection<int, EntityLink> $entityLinks
 */
#[Fillable([
    'mailbox_id', 'provider_message_id', 'provider_thread_id', 'message_id_header',
    'in_reply_to', 'headers', 'subject', 'from_name', 'from_email', 'to', 'cc', 'sent_at',
    'received_at', 'snippet', 'body_text', 'body_html', 'content_html', 'content_text', 'quotes', 'content_hash', 'label_ids', 'attachments',
    'has_attachments', 'source', 'imported_by_user_id',
])]
class Email extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EmailFactory> */
    use HasFactory;

    /**
     * Mail that comes in shows in an open inbox. An import of a mailbox's
     * history stays quiet: it would only be thousands of reloads.
     */
    protected static function booted(): void
    {
        static::created(function (Email $email): void {
            if ($email->source !== EmailSource::Import) {
                AccountChanged::dispatch($email->account_id, AccountTopic::Mail);
            }
        });
    }

    /**
     * @return BelongsTo<Mailbox, $this>
     */
    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(Mailbox::class);
    }

    /**
     * @return BelongsTo<Colleague, $this>
     */
    public function colleague(): BelongsTo
    {
        return $this->belongsTo(Colleague::class);
    }

    /**
     * The mail of Howy's this one replies to.
     *
     * @return BelongsTo<OutboundMail, $this>
     */
    public function outboundMail(): BelongsTo
    {
        return $this->belongsTo(OutboundMail::class);
    }

    /**
     * The mail of Howy's it is, when Howy sent it.
     *
     * @return BelongsTo<OutboundMail, $this>
     */
    public function sentMail(): BelongsTo
    {
        return $this->belongsTo(OutboundMail::class, 'sent_mail_id');
    }

    /**
     * Everything Howy did with it: reading it, answering it, learning from
     * what it says. Its attachments are read in runs of their own documents.
     *
     * @return HasMany<Run, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class)->orderBy('id');
    }

    /**
     * The run it was read in, the latest time.
     *
     * @return HasOne<Run, $this>
     */
    public function readRun(): HasOne
    {
        return $this->currentRunOf(RunKind::Read);
    }

    /**
     * @return HasOne<Run, $this>
     */
    public function answerRun(): HasOne
    {
        return $this->currentRunOf(RunKind::Answer);
    }

    /**
     * The run that learned from what it says.
     *
     * @return HasOne<Run, $this>
     */
    public function learnRun(): HasOne
    {
        return $this->currentRunOf(RunKind::Learn);
    }

    /**
     * @return HasManyThrough<Statement, Run, $this>
     */
    public function statements(): HasManyThrough
    {
        return $this->hasManyThrough(Statement::class, Run::class);
    }

    /**
     * Whether an attachment can still be fetched from the mailbox it came in
     * on.
     *
     * @param  array{attachment_id: string|null, ...}|null  $attachment
     */
    public function canFetch(?array $attachment): bool
    {
        return ($attachment['attachment_id'] ?? null) !== null && $this->mailbox?->isActive() === true;
    }

    /**
     * What became of its attachments.
     *
     * @return HasMany<EmailAttachment, $this>
     */
    public function attachmentDecisions(): HasMany
    {
        return $this->hasMany(EmailAttachment::class)->orderBy('position');
    }

    /**
     * Read before: what it says is known, whatever came of it. A reading that
     * failed, or never got that far, does not count.
     *
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function wasRead(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($this->qualifyColumn('skip_reason'), EmailSkipReason::NothingNew)
            ->orWhereHas('runs', fn (Builder $runs) => $runs
                ->where('kind', RunKind::Read)
                ->whereNotNull('worked_at')
                ->where('status', '!=', RunStatus::Failed)));
    }

    /**
     * Mail that came in and was not imported, left alone or read yet.
     */
    public function awaitsReading(): bool
    {
        return $this->source !== EmailSource::Import && $this->skip_reason === null && $this->readRun === null;
    }

    /**
     * @return HasOne<Run, $this>
     */
    private function currentRunOf(RunKind $kind): HasOne
    {
        return $this->hasOne(Run::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query
            ->where('kind', $kind)
            ->whereNull('superseded_at'));
    }

    /**
     * Who wrote it, as people know them.
     */
    public function senderName(): ?string
    {
        return $this->sent_mail_id !== null ? 'Howy' : ($this->from_name ?? $this->from_email);
    }

    /**
     * The value of a header, matched case-insensitively; the first one wins.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers ?? [] as $header) {
            if (strcasecmp($header['name'], $name) === 0) {
                return $header['value'];
            }
        }

        return null;
    }

    /**
     * What it is about.
     *
     * @return HasMany<EntityLink, $this>
     */
    public function entityLinks(): HasMany
    {
        return $this->hasMany(EntityLink::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'to' => 'array',
            'cc' => 'array',
            'quotes' => 'array',
            'label_ids' => 'array',
            'attachments' => 'array',
            'has_attachments' => 'boolean',
            'source' => EmailSource::class,
            'skip_reason' => EmailSkipReason::class,
            'skip_reference_ids' => 'array',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }
}
