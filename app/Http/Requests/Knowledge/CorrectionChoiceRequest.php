<?php

namespace App\Http\Requests\Knowledge;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Where a fact that contradicts what holds where it goes ends up.
 */
class CorrectionChoiceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'fact_id' => ['required', 'integer'],
            'choice' => ['required', Rule::in(['move', 'keep', 'ignore'])],
        ];
    }
}
