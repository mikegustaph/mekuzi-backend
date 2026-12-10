<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TradingRequest extends FormRequest
{
    public function rules(): array
    {
        $method = Rule::in(['cash', 'mobile_money', 'card', 'bank_transfer']);
        $money = ['integer', 'min:0', 'max:9999999999999'];

        return match ($this->route()->getName()) {
            'trading.category' => [
                'id' => ['sometimes', 'integer', 'min:1'],
                'name' => ['required', 'string', 'max:100'],
            ],
            'trading.menu-item' => [
                'id' => ['sometimes', 'integer', 'min:1'],
                'name' => ['required', 'string', 'max:120'],
                'menu_category_id' => ['required', 'integer', 'min:1'],
                'price_minor' => ['required', 'integer', 'min:1', 'max:999999999'],
                'active' => ['required', 'boolean'],
            ],
            'trading.tax' => ['sales_tax_bps' => ['required', 'integer', 'between:0,10000']],
            'trading.sale' => [
                'transaction_id' => ['required', 'uuid'],
                'items' => ['required', 'array', 'min:1', 'max:100'],
                'items.*' => ['required', 'array:menu_item_id,quantity,price_minor'],
                'items.*.menu_item_id' => ['required', 'integer', 'min:1', 'distinct'],
                'items.*.quantity' => ['required', 'integer', 'between:1,999'],
                'items.*.price_minor' => ['required', 'integer', 'between:1,999999999'],
                'expected_total_minor' => ['required', ...$money],
                'discount_minor' => ['sometimes', ...$money],
                'payment_minor' => ['required', ...$money],
                'payment_method' => ['required_unless:payment_minor,0', 'nullable', $method],
                'customer_name' => ['nullable', 'string', 'max:150'],
                'customer_id' => ['nullable', 'uuid'],
            ],
            'trading.payment', 'trading.customer-payment' => [
                'transaction_id' => ['required', 'uuid'],
                'amount_minor' => ['required', 'integer', 'between:1,9999999999999'],
                'method' => ['required', $method],
            ],
            'trading.reverse' => ['reason' => ['required', 'string', 'max:250']],
            'trading.dashboard' => [
                'from' => ['required_with:to', 'date_format:Y-m-d'],
                'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            ],
        };
    }
}
