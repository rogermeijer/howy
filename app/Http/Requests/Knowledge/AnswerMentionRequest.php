<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\ContributionValidationRules;
use App\Concerns\EntityValidationRules;
use App\Enums\MentionAnswer;
use App\Models\Entity;
use App\Models\EntityType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a name on a check page is. Which mention it is about is looked up
 * within the contribution.
 */
class AnswerMentionRequest extends FormRequest
{
    use ContributionValidationRules, EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->seenRules(),
            // Nothing: what Howy suggests, again.
            'answer' => ['present', 'nullable', Rule::enum(MentionAnswer::class)],
            'entity_id' => ['required_if:answer,existing', 'nullable', 'integer', $this->existsRule(Entity::class)],
            'type_id' => ['required_if:answer,new', 'nullable', 'integer', $this->existsRule(EntityType::class)],
            'name' => ['required_if:answer,new', 'nullable', 'string', 'max:160'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }
}
