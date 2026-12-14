<?php

namespace App\Services\Paddle;

/**
 * Paddle-Signature check (spec 0019, AC-11). Header is `ts=<unix>;h1=<hex>` (several h1 values may be present).
 * Signed content is "{ts}:{raw body}", HMAC-SHA256 with the account's webhook secret, hex encoded.
 */
class PaddleWebhookSignature
{
    public static function isValid(string $rawBody, string $header, ?string $secret, ?int $now = null): bool
    {
        if ($secret === null || $secret === '' || $header === '') {
            return false;
        }

        $timestamp = null;
        $hashes = [];

        foreach (explode(';', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 'ts') {
                $timestamp = $value;
            } elseif ($key === 'h1' && $value !== '') {
                $hashes[] = $value;
            }
        }

        $tolerance = (int) config('services.paddle.webhook_tolerance_seconds', 300);

        if ($timestamp === null || ! ctype_digit($timestamp) || $hashes === []
            || abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.':'.$rawBody, $secret);

        foreach ($hashes as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
