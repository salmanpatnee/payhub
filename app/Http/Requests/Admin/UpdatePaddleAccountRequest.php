<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesPaddleKeyMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePaddleAccountRequest extends FormRequest
{
    use ValidatesPaddleKeyMode;

    public function authorize(): bool
    {
        return $this->user()->hasRole('admin');
    }

    public function rules(): array
    {
        return [
            'account_name' => ['required', 'string', 'max:255'],
            'prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/'],
            'environment' => ['required', Rule::in(['sandbox', 'live'])],
            // Blank = keep the stored value.
            'api_key' => ['nullable', 'string', 'max:512'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'client_token' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_]+$/'],
            'product_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            // A blank key keeps the stored one, so the stored key must also fit the chosen environment.
            $account = $this->route('paddle_account');
            $this->checkKeyMode($validator, $this->typed('api_key') ?? $account?->api_key, $this->typed('client_token'));
        }];
    }
}
