<?php

namespace App\Services\Dodo;

/**
 * Standard Webhooks signature check for Dodo (spec 0017, AC-11).
 *
 * Signed content is "{webhook-id}.{webhook-timestamp}.{raw body}", HMAC-SHA256, base64 encoded.
 * The key is the account secret with any `whsec_` prefix removed, then base64 decoded. The header
 * may hold several space separated "v1,<base64>" values and any one match passes.
 */
class DodoWebhookSignature
{
    public static function isValid(string $rawBody, string $id, string $timestamp, string $header, ?string $secret, ?int $now = null): bool
    {
        if ($secret === null || $secret === '' || $id === '' || $timestamp === '' || $header === '') {
            return false;
        }

        $tolerance = (int) config('services.dodo.webhook_tolerance_seconds', 300);

        if (! ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        $key = self::key($secret);

        if ($key === null) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$rawBody, $key, true));

        foreach (preg_split('/\s+/', trim($header)) ?: [] as $candidate) {
            if (str_starts_with($candidate, 'v1,') && hash_equals($expected, substr($candidate, 3))) {
                return true;
            }
        }

        return false;
    }

    private static function key(string $secret): ?string
    {
        $withoutPrefix = preg_replace('/^whsec_/', '', $secret) ?? $secret;
        $decoded = base64_decode($withoutPrefix, true);

        return $decoded !== false && $decoded !== '' ? $decoded : null;
    }
}
