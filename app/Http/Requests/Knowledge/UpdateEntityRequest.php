<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\EntityValidationRules;
use App\Models\Entity;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEntityRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->entityRules($this->route('entity') instanceof Entity ? $this->route('entity') : null);
    }
}
