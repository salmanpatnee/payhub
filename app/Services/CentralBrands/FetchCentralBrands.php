<?php

namespace App\Services\CentralBrands;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * The one outgoing call to Central (spec 0022, AC-2, AC-8). HTTPS only, 10 second timeout,
 * no redirects, no retry. Returns the decoded reply or throws a BrandSyncRefused with a fixed message.
 */
class FetchCentralBrands
{
    /** @return array<string, mixed> */
    public function __invoke(string $baseUrl, #[SensitiveParameter] string $token): array
    {
        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->withoutRedirecting()
                ->get(rtrim($baseUrl, '/').'/api/payhub/v1/brands');
        } catch (ConnectionException) {
            throw new BrandSyncRefused('Brand sync: could not reach Central (network error or timeout). Nothing changed.');
        }

        $status = $response->status();

        if ($status === 401) {
            throw new BrandSyncRefused('Brand sync: Central refused the token (401). Check CENTRAL_BRANDS_TOKEN. Nothing changed.', isError: true);
        }

        if ($status === 429) {
            $wait = (int) $response->header('Retry-After');

            throw new BrandSyncRefused('Brand sync: Central asked us to slow down (429). Paused.', pauseSeconds: min(max($wait, 1), 3600));
        }

        if ($status !== 200) {
            throw new BrandSyncRefused('Brand sync: Central answered with an unexpected status. Nothing changed.');
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new BrandSyncRefused('Brand sync: Central reply was not valid JSON. Nothing changed.');
        }

        return $body;
    }
}
