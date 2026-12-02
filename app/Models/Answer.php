<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\AccountTopic;
use App\Enums\AnswerRating;
use App\Events\AccountChanged;
use Database\Factories\AnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A question put to Howy and what the knowledge base had to say about it.
 * How it gets to whoever asked is up to what set the run off.
 *
 * @phpstan-type Citation array{type: 'document'|'email', id: int, title: string, section_id: int|null, heading_path: string|null, page: int|null, about?: list<string>}
 *
 * @property int $id
 * @property int $account_id
 * @property int $run_id
 * @property string $question
 * @property string|null $language
 * @property list<int>|null $entity_ids what it was asked about; null: not about anything in particular
 * @property string|null $answer
 * @property float|null $confidence
 * @property string|null $gaps
 * @property string|null $reasoning how the model got to it, in its own words
 * @property list<Citation>|null $citations
 * @property list<Citation>|null $considered everything the search gave to answer from, cited or not
 * @property AnswerRating|null $rating how whoever asked rated the answer
 * @property string|null $rating_note
 * @property Carbon|null $rated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read Run $run
 */
#[Fillable(['run_id', 'question', 'language', 'entity_ids', 'answer', 'confidence', 'gaps', 'reasoning', 'citations', 'considered', 'rating', 'rating_note', 'rated_at'])]
class Answer extends Model
{
    use BelongsToAccount;

    /** @use HasFactory<AnswerFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(function (Answer $answer): void {
            AccountChanged::dispatch($answer->account_id, AccountTopic::Runs);
        });
    }

    /**
     * @return BelongsTo<Run, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entity_ids' => 'array',
            'confidence' => 'float',
            'citations' => 'array',
            'considered' => 'array',
            'rating' => AnswerRating::class,
            'rated_at' => 'datetime',
        ];
    }
}
