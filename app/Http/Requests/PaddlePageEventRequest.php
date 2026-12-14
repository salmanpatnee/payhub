<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A diagnostic report from the Paddle pay page (spec 0019, AC-15): the frame did not load, errored or
 * stalled. It carries no card value, token, name, email or amount.
 */
class PaddlePageEventRequest extends FormRequest
{
    public const EVENTS = ['sdk_load_failed', 'init_failed', 'checkout_error', 'checkout_failed', 'timed_out'];

    public function authorize(): bool
    {
        return true; // public, scoped by the payment UUID
    }

    public function rules(): array
    {
        return [
            'event' => ['required', Rule::in(self::EVENTS)],
            'code' => ['nullable', 'string', 'max:500'],
            'detail' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
