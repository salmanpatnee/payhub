<?php

namespace App\Http\Requests\Central;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Base for the central dashboard API requests: a bad input is always the fixed
 * `invalid_request` JSON, never a message that echoes the input back.
 */
abstract class CentralApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(['error' => 'invalid_request'], 422));
    }
}
