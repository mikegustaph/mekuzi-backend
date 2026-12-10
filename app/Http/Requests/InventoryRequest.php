<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventoryRequest extends FormRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'inventory.ingredient' => [
                'id' => ['sometimes', 'integer', 'min:1'],
                'name' => ['required', 'string', 'max:150'],
                'unit' => ['required', 'string', 'max:20'],
                'minimum_milli' => ['required', 'integer', 'between:0,999999999'],
            ],
            'inventory.adjust' => [
                'type' => ['required', Rule::in(['adjustment', 'waste', 'spoilage', 'return'])],
                'quantity_milli' => ['required', 'integer', 'between:-999999999,999999999', 'not_in:0'],
                'note' => ['required', 'string', 'max:250'],
            ],
            'inventory.recipe' => [
                'ingredients' => ['present', 'array', 'max:80'],
                'ingredients.*' => ['required', 'array:inventory_id,quantity_milli'],
                'ingredients.*.inventory_id' => ['required', 'integer', 'min:1', 'distinct'],
                'ingredients.*.quantity_milli' => ['required', 'integer', 'between:1,999999999'],
            ],
        };
    }
}
