<?php

namespace App\Http\Requests\Settings;

use App\Concerns\EntityValidationRules;
use App\Models\EntityType;
use Illuminate\Foundation\Http\FormRequest;

class EntityTypeRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->entityTypeRules($this->route('entityType') instanceof EntityType ? $this->route('entityType') : null);
    }
}
