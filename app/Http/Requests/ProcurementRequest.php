<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProcurementRequest extends FormRequest
{
    public function rules(): array
    {
        $transaction = ['required', 'uuid'];
        $money = ['required', 'integer', 'between:0,99999999999'];
        $quantity = ['required', 'integer', 'between:1,999999999'];
        $image = ['nullable', 'string', 'max:2800000', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            $bytes = base64_decode($value, true);
            $metadata = $bytes === false ? false : @getimagesizefromstring($bytes);
            if ($metadata === false || ! in_array($metadata[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                $fail('Choose a JPEG or PNG receipt photo.');
            }
        }];

        return match ($this->route()->getName()) {
            'procurement.expense' => [
                'transaction_id' => $transaction,
                'expense_category_id' => ['required', 'integer', 'min:1'],
                'description' => ['required', 'string', 'max:500'],
                'amount_minor' => ['required', 'integer', 'between:1,99999999999'],
                'method' => ['required', Rule::in(['cash', 'mobile_money', 'card', 'bank_transfer'])],
                'expense_date' => ['required', 'date_format:Y-m-d'],
                'receipt_image' => $image,
            ],
            'procurement.shopping' => [
                'transaction_id' => $transaction,
                'name' => ['required', 'string', 'max:150'],
                'items' => ['required', 'array', 'min:1', 'max:80'],
                'items.*' => ['required', 'array:ingredient,unit,quantity_milli,estimated_minor,notes'],
                'items.*.ingredient' => ['required', 'string', 'max:150'],
                'items.*.unit' => ['required', 'string', 'max:20'],
                'items.*.quantity_milli' => $quantity,
                'items.*.estimated_minor' => $money,
                'items.*.notes' => ['nullable', 'string', 'max:250'],
            ],
            'procurement.purchase' => [
                'purchase_date' => ['required', 'date_format:Y-m-d'],
                'supplier_name' => ['required', 'string', 'max:150'],
                'receipt_image' => $image,
                'items' => ['required', 'array', 'min:1', 'max:80'],
                'items.*' => ['required', 'array:id,actual_quantity_milli,actual_minor'],
                'items.*.id' => ['required', 'integer', 'min:1', 'distinct'],
                'items.*.actual_quantity_milli' => ['required', 'integer', 'between:0,999999999'],
                'items.*.actual_minor' => $money,
            ],
            'procurement.review-expense', 'procurement.review-shopping' => [
                'decision' => ['required', Rule::in(['approve', 'reject'])],
                'note' => ['required_if:decision,reject', 'nullable', 'string', 'max:250'],
            ],
        };
    }
}
