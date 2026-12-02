<?php

namespace App\Models;

use App\Concerns\BelongsToAccount;
use App\Enums\KnowledgeOrigin;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What an account's knowledge base is about, in a few sentences: what new
 * documents and mail are held against. Howy keeps it up to date with what is
 * approved, until an administrator writes it themselves (origin manual); then
 * Howy leaves it alone.
 *
 * @property int $id
 * @property int $account_id
 * @property string|null $text
 * @property KnowledgeOrigin $origin
 * @property string|null $input_hash
 * @property string|null $model
 * @property int|null $edited_by_user_id
 * @property Carbon|null $written_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account $account
 * @property-read User|null $editedBy
 */
#[Fillable(['text', 'origin', 'input_hash', 'model', 'edited_by_user_id', 'written_at'])]
class KnowledgeProfile extends Model
{
    use BelongsToAccount;

    /**
     * @return BelongsTo<User, $this>
     */
    public function editedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by_user_id');
    }

    public function isManual(): bool
    {
        return $this->origin === KnowledgeOrigin::Manual;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin' => KnowledgeOrigin::class,
            'written_at' => 'datetime',
        ];
    }
}
