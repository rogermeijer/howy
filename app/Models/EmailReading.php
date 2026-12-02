<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\EmailIntent;
use App\Enums\InterpretationMode;
use App\Enums\SenderAccess;
use Database\Factories\EmailReadingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How a run read a mail, with which earlier mails of its thread in mind, and
 * why that led to the runs it set off, or did not.
 *
 * @phpstan-type Decision array{action: 'answer'|'learn'|'history', taken: bool, reason: string}
 *
 * @property int $id
 * @property int $account_id
 * @property int $run_id
 * @property int $email_id
 * @property InterpretationMode $mode
 * @property SenderAccess $sender_access
 * @property EmailIntent|null $intent
 * @property float|null $intent_confidence
 * @property string|null $summary
 * @property string|null $reasoning why the model read it so, in its own words
 * @property string|null $language
 * @property list<int>|null $context_email_ids
 * @property list<Decision>|null $decisions
 * @property int|null $history_version_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run $run
 * @property-read Email $email
 * @property-read DocumentVersion|null $historyVersion
 */
#[Fillable([
    'run_id', 'email_id', 'mode', 'sender_access', 'intent', 'intent_confidence', 'summary', 'reasoning', 'language',
    'context_email_ids', 'decisions', 'history_version_id',
])]
class EmailReading extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<EmailReadingFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'mode' => 'addressed',
        'sender_access' => 'learn_answer',
    ];

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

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
    public function historyVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'history_version_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => InterpretationMode::class,
            'sender_access' => SenderAccess::class,
            'intent' => EmailIntent::class,
            'intent_confidence' => 'float',
            'context_email_ids' => 'array',
            'decisions' => 'array',
        ];
    }
}
