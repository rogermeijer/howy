<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\EntityValidationRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreEntityIdentifierRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->identifierRules();
    }
}
