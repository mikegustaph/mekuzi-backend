<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiptPrintRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'attempt_id' => ['required', 'uuid'],
            'receipt_kind' => ['required', Rule::in(['sale', 'payment', 'refund'])],
            'payment_id' => ['nullable', 'prohibited_unless:receipt_kind,payment', 'required_if:receipt_kind,payment', 'integer', 'min:1'],
            'transport' => ['required', Rule::in(['lan', 'bluetooth'])],
            'result' => ['required', Rule::in(['acknowledged', 'unconfirmed', 'failed'])],
        ];
    }
}
