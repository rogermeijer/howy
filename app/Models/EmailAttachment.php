<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AttachmentDecision;
use Database\Factories\EmailAttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What became of one of a mail's attachments: new to the knowledge base (and
 * the version it became), known already (and the version it is), left out
 * with why, or not readable. The attachment itself, as the mail carried it,
 * is in emails.attachments at the same position.
 *
 * @property int $id
 * @property int $account_id
 * @property int $email_id
 * @property int $position
 * @property string|null $part_id
 * @property string|null $sha256
 * @property AttachmentDecision|null $decision
 * @property string|null $reason
 * @property int|null $document_version_id
 * @property int|null $run_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Email $email
 * @property-read DocumentVersion|null $documentVersion
 * @property-read Run|null $run
 */
#[Fillable(['email_id', 'position', 'part_id', 'sha256', 'decision', 'reason', 'document_version_id', 'run_id'])]
class EmailAttachment extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EmailAttachmentFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Email, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }

    /**
     * @return BelongsTo<DocumentVersion, $this>
     */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /**
     * What it comes down to now: a file that is known may have been kept out.
     */
    public function standing(): ?AttachmentDecision
    {
        return $this->decision === AttachmentDecision::Known && $this->documentVersion?->isRejected() === true
            ? AttachmentDecision::Rejected
            : $this->decision;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decision' => AttachmentDecision::class,
        ];
    }
}
