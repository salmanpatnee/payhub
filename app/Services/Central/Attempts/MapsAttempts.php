<?php

namespace App\Services\Central\Attempts;

use Carbon\CarbonInterface;

/**
 * Shared row shaping for the attempt mappers.
 */
trait MapsAttempts
{
    /**
     * @return array{at: string, status: string, reason: string}
     */
    protected function row(?CarbonInterface $at, string $status, string $reason): array
    {
        return [
            'at' => $at?->copy()->setTimezone((string) config('central.timezone'))->toIso8601String() ?? '',
            'status' => $status,
            'reason' => $reason,
        ];
    }

    /**
     * @param  list<array{at: string, status: string, reason: string}>  $rows
     * @return list<array{at: string, status: string, reason: string}>
     */
    protected function newestFirst(array $rows, int $cap): array
    {
        usort($rows, fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return array_slice($rows, 0, $cap);
    }
}
