<?php

namespace App\Http\Requests\Central;

use App\Services\Central\CentralWindows;
use Illuminate\Validation\Rule;

class CentralCustomerListRequest extends CentralApiRequest
{
    use HasCentralRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'window' => ['nullable', Rule::in(CentralWindows::NAMES)],
            'type' => ['nullable', Rule::in(['new', 'existing', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            ...$this->rangeRules(),
        ];
    }

    public function after(): array
    {
        return [$this->rangeCheck()];
    }

    public function windowName(): string
    {
        return (string) ($this->query('window') ?: 'today');
    }

    public function type(): string
    {
        return (string) ($this->query('type') ?: 'all');
    }

    public function searchText(): ?string
    {
        $search = trim((string) $this->query('search'));

        return $search === '' ? null : $search;
    }

    public function page(): int
    {
        return max(1, (int) $this->query('page', 1));
    }

    public function perPage(): int
    {
        $default = (int) config('central.customers.per_page');
        $max = (int) config('central.customers.max_per_page');

        return min($max, max(1, (int) $this->query('per_page', $default)));
    }
}
