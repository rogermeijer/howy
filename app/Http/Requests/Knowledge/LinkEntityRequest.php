<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\EntityValidationRules;
use App\Models\Entity;
use Illuminate\Foundation\Http\FormRequest;

class LinkEntityRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['entity_id' => ['required', 'integer', $this->existsRule(Entity::class)]];
    }
}
