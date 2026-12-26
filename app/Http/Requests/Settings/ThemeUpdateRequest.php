<?php

namespace App\Http\Requests\Settings;

use App\Enums\GuestTheme;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ThemeUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'theme' => ['required', 'string', Rule::enum(GuestTheme::class)->only(GuestTheme::selectable())],
        ];
    }

    public function theme(): GuestTheme
    {
        return GuestTheme::from($this->validated('theme'));
    }
}
