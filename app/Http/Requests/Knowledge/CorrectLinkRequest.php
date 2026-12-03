<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\EntityValidationRules;
use App\Enums\CorrectionAnswer;
use App\Models\Entity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What something is about instead of what Howy took it to be about.
 */
class CorrectLinkRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'answer' => ['required', Rule::in([CorrectionAnswer::Other->value, CorrectionAnswer::Company->value, CorrectionAnswer::Outside->value])],
            'entity_id' => ['nullable', 'required_if:answer,'.CorrectionAnswer::Other->value, 'integer', $this->existsRule(Entity::class)],
            'with_facts' => ['sometimes', 'boolean'],
        ];
    }
}
