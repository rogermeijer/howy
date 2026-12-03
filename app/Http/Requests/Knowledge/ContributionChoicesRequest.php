<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\ContributionValidationRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Choices on a check page, with the fingerprints of what was on it. What a
 * choice is about is looked up within the contribution (ContributionChoices).
 */
class ContributionChoicesRequest extends FormRequest
{
    use ContributionValidationRules;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->seenRules(),
            'choices' => ['required', 'array', 'list', 'max:500'],
            'choices.*.key' => ['required', 'string', 'max:100'],
            'choices.*.choice' => ['present', 'nullable', 'string', 'in:new,keep,add,omit'],
        ];
    }
}
