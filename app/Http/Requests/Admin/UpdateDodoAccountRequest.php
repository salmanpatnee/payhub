<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesDodoKeyMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDodoAccountRequest extends FormRequest
{
    use ValidatesDodoKeyMode;

    public function authorize(): bool
    {
        return $this->user()->hasRole('admin');
    }

    public function rules(): array
    {
        return [
            'account_name' => ['required', 'string', 'max:255'],
            'prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/'],
            'environment' => ['required', Rule::in(['test_mode', 'live_mode'])],
            'checkout_mode' => ['sometimes', Rule::in(['redirect', 'embed'])],
            // Blank = keep the stored value.
            'api_key' => ['nullable', 'string', 'max:512'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'product_id_usd' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
            'product_id_gbp' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            // A blank key keeps the stored one, so the stored key must also fit the chosen mode.
            $account = $this->route('dodo_account');
            $this->checkKeyMode($validator, $this->keyToCheck() ?? $account?->api_key);
        }];
    }
}
