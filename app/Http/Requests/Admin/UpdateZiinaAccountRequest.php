<?php

namespace App\Http\Requests\Admin;

use App\Models\ZiinaAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateZiinaAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasRole('admin');
    }

    public function rules(): array
    {
        return [
            'account_name' => ['required', 'string', 'max:255'],
            'prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/'],
            'is_test_mode' => ['required', 'boolean'],
            // Blank = keep the stored key.
            'api_key' => ['nullable', 'string', 'max:4096'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $account = $this->route('ziina_account');

            if ($account instanceof ZiinaAccount && $this->filled('api_key') && $account->hasLinkThatNeedsKey()) {
                $validator->errors()->add('api_key', 'This account has a Ziina link that may still be paid, or was made in the last 72 hours, so the key cannot be changed yet.');
            }
        }];
    }
}
