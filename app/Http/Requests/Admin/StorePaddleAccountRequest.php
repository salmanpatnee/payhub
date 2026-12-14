<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesPaddleKeyMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePaddleAccountRequest extends FormRequest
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
            'api_key' => ['required', 'string', 'max:512'],
            // Optional on save: it is pasted from Paddle's dashboard once the notification destination is added.
            'webhook_secret' => ['nullable', 'string', 'max:512'],
            'client_token' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_]+$/'],
            'product_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkKeyMode($validator, $this->typed('api_key'), $this->typed('client_token'))];
    }
}
