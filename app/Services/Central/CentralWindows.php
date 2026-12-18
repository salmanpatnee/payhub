<?php

namespace App\Services\Central;

use Carbon\CarbonImmutable;

/**
 * Window edges for the central dashboard API (contract v1). Edges are cut in
 * CENTRAL_TIMEZONE; callers convert them to the app timezone before querying.
 * Shared by the summary and the customer list so both use the same edges.
 */
class CentralWindows
{
    /** Window names in the order the summary reports them. */
    public const NAMES = ['all_time', 'today', 'this_month', 'last_30_days'];

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('central.timezone'));
    }

    /**
     * @return array<string, array{0: ?CarbonImmutable, 1: ?CarbonImmutable}>
     */
    public function all(CarbonImmutable $now): array
    {
        $today = $now->startOfDay();

        return [
            'all_time' => [null, null],
            'today' => [$today, $today->addDay()],
            'this_month' => [$now->startOfMonth(), $now->startOfMonth()->addMonth()],
            'last_30_days' => [$today->subDays(29), $today->addDay()],
        ];
    }

    /**
     * A custom range of whole days: `$from` 00:00 up to, not including, the day after `$to`.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function custom(string $from, string $to): array
    {
        $timezone = (string) config('central.timezone');

        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone),
            CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)->addDay(),
        ];
    }

    /**
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public function edges(string $name, CarbonImmutable $now): array
    {
        return $this->all($now)[$name];
    }
}
