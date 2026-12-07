<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A diagnostic report from the Dodo embed pay page (spec 0018, AC-9): the frame did not load, errored or
 * expired. It carries no card value, token, name, email or amount.
 */
class DodoPageEventRequest extends FormRequest
{
    public const EVENTS = ['sdk_not_loaded', 'frame_not_ready', 'frame_error', 'link_expired', 'mount_failed'];

    public function authorize(): bool
    {
        return true; // public, scoped by the payment UUID
    }

    public function rules(): array
    {
        return [
            'event' => ['required', Rule::in(self::EVENTS)],
            'code' => ['nullable', 'string', 'max:500'],
            'message' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
