<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\ContributionValidationRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Approving or keeping out what was on a check page, as it was seen.
 */
class DecideContributionRequest extends FormRequest
{
    use ContributionValidationRules;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...$this->seenRules(),
            'confirmed' => ['sometimes', 'boolean'],
        ];
    }
}
