<?php

namespace App\Http\Requests\Knowledge;

use App\Concerns\EntityValidationRules;
use App\Models\Entity;
use Illuminate\Foundation\Http\FormRequest;

class StoreEntityRelationRequest extends FormRequest
{
    use EntityValidationRules;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'entity_relation_type_id' => ['required', 'integer'],
            'entity_id' => ['required', 'integer', $this->existsRule(Entity::class)],
            // Read from the other side: the one it is added to is the target.
            'inverse' => ['required', 'boolean'],
        ];
    }
}
