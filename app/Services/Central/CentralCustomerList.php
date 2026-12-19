<?php

namespace App\Services\Central;

use Carbon\CarbonImmutable;

/**
 * Reply body for GET /api/central/v1/customers (contract v1).
 */
class CentralCustomerList
{
    public function __construct(
        private readonly CentralWindows $windows,
        private readonly CentralCustomers $customers,
    ) {}

    /**
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $range  Replaces the named window with one `custom` window.
     * @return array<string, mixed>
     */
    public function build(string $windowName, string $type, ?string $search, int $page, int $perPage, ?array $range = null): array
    {
        $now = $this->windows->now();
        [$from, $to] = $range ?? $this->windows->edges($windowName, $now);
        $windowName = $range ? 'custom' : $windowName;

        $result = $this->customers->list($from, $to, $type, $search, $page, $perPage);

        return [
            'contract_version' => 'v1',
            'deployment' => [
                'key' => config('central.deployment_key'),
                'name' => config('central.deployment_name') ?: config('app.name'),
                'app_release' => config('sentry.release') ?: null,
            ],
            'generated_at' => $now->toIso8601String(),
            'timezone' => (string) config('central.timezone'),
            'window' => [
                'name' => $windowName,
                'from' => $from?->toIso8601String(),
                'to' => $to?->toIso8601String(),
            ],
            'data' => $result['rows'],
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
                'last_page' => max(1, (int) ceil($result['total'] / $perPage)),
            ],
        ];
    }
}
