<?php

namespace App\Http\Requests\Settings;

use App\Concerns\EntityValidationRules;
use App\Models\EntityRelationType;
use Illuminate\Foundation\Http\FormRequest;

class EntityRelationTypeRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->relationTypeRules($this->route('relationType') instanceof EntityRelationType ? $this->route('relationType') : null);
    }
}
