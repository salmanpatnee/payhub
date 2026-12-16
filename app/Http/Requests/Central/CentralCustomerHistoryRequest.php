<?php

namespace App\Http\Requests\Central;

class CentralCustomerHistoryRequest extends CentralApiRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->query('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }

    public function customerEmail(): string
    {
        return mb_strtolower(trim((string) $this->query('email')));
    }
}
