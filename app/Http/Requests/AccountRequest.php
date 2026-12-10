<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['email', 'username', 'identifier'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => mb_strtolower($this->input($field))]);
            }
        }
        if (is_string($this->input('currency'))) {
            $this->merge(['currency' => strtoupper($this->input('currency'))]);
        }
    }

    public function rules(): array
    {
        $email = ['required', 'string', 'email:rfc', 'max:254'];
        $passwordInput = ['required', 'string', 'max:72', function (string $field, mixed $value, \Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail('The password may not exceed 72 bytes.');
            }
        }];
        $password = [...$passwordInput, 'confirmed', Password::min(12)];
        $code = ['required', 'string', 'max:128'];

        return match ($this->route()->getName()) {
            'account.login' => [
                'identifier' => ['required', 'string', 'max:254'],
                'password' => $passwordInput,
                'remember' => ['sometimes', 'boolean'],
            ],
            'account.register' => [
                'name' => ['required', 'string', 'max:120'],
                'email' => [...$email, 'unique:users,email'],
                'username' => ['required', 'regex:/\A[a-z0-9_]{3,32}\z/', 'unique:users,username'],
                'password' => $password,
                'remember' => ['sometimes', 'boolean'],
                'invitation' => ['nullable', 'string', 'max:128', 'prohibits:restaurant_name'],
                'restaurant_name' => ['required_without:invitation', 'nullable', 'string', 'max:150'],
                'currency' => ['required_with:restaurant_name', 'nullable', 'regex:/\A[A-Z]{3}\z/'],
                'timezone' => ['required_with:restaurant_name', 'nullable', 'timezone:all', 'max:64'],
                'telephone' => ['nullable', 'string', 'max:40'],
                'restaurant_email' => ['nullable', 'email:rfc', 'max:254'],
                'address' => ['nullable', 'string', 'max:255'],
                'logo_url' => ['nullable', 'url:https', 'max:2048'],
                'receipt_footer' => ['nullable', 'string', 'max:255'],
                'tax_number' => ['nullable', 'string', 'max:80'],
            ],
            'account.forgot' => ['email' => $email],
            'account.reset' => ['email' => $email, 'token' => $code, 'password' => $password],
            'restaurant.invite' => ['email' => $email, 'role' => ['required', Rule::in(['admin', 'manager', 'staff'])]],
            'restaurant.accept' => ['invitation' => $code],
        };
    }
}
