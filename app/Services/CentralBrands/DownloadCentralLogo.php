<?php

namespace App\Services\CentralBrands;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Downloads one logo (spec 0022, AC-5). Same host and port as Central's base URL, HTTPS only, no redirects,
 * 10 second timeout, 2 MB cap enforced while reading, type read from the bytes, SHA 256 must match the reply.
 * Returns the saved path on the public disk, or null (the caller keeps the old logo). Sends no token.
 */
class DownloadCentralLogo
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** @var array<string, string> */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
    ];

    public function __invoke(string $baseUrl, mixed $logoUrl, mixed $expectedHash): ?string
    {
        if (! is_string($logoUrl) || ! is_string($expectedHash) || preg_match('/^[0-9a-f]{64}$/D', $expectedHash) !== 1) {
            return null;
        }

        if (! $this->isSameOrigin($baseUrl, $logoUrl)) {
            return null;
        }

        $bytes = $this->read($logoUrl);

        if ($bytes === null || ! hash_equals($expectedHash, hash('sha256', $bytes))) {
            return null;
        }

        $extension = self::EXTENSIONS[$this->detectType($bytes) ?? ''] ?? null;

        if ($extension === null) {
            return null;
        }

        $path = 'brands/'.Str::random(40).'.'.$extension;

        return Storage::disk('public')->put($path, $bytes) ? $path : null;
    }

    private function isSameOrigin(string $baseUrl, string $logoUrl): bool
    {
        $base = parse_url($baseUrl);
        $logo = parse_url($logoUrl);

        if (! is_array($base) || ! is_array($logo) || isset($logo['user']) || isset($logo['pass'])) {
            return false;
        }

        return strtolower($logo['scheme'] ?? '') === 'https'
            && strtolower($base['scheme'] ?? '') === 'https'
            && isset($base['host'], $logo['host'])
            && strtolower($base['host']) === strtolower($logo['host'])
            && ($base['port'] ?? 443) === ($logo['port'] ?? 443);
    }

    private function read(string $url): ?string
    {
        try {
            $response = Http::timeout(10)->withoutRedirecting()->withOptions(['stream' => true])->get($url);

            if ($response->status() !== 200) {
                return null;
            }

            $length = $response->header('Content-Length');

            if ($length !== '' && (int) $length > self::MAX_BYTES) {
                return null;
            }

            $stream = $response->toPsrResponse()->getBody();
            $bytes = '';

            while (! $stream->eof()) {
                $bytes .= $stream->read(8192);

                if (strlen($bytes) > self::MAX_BYTES) {
                    return null;
                }
            }

            return $bytes === '' ? null : $bytes;
        } catch (ConnectionException) {
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function detectType(string $bytes): ?string
    {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: null;

        if (isset(self::EXTENSIONS[$type ?? '']) && $type !== 'image/svg+xml') {
            return $type;
        }

        // finfo reports an SVG as svg, xml or plain text depending on the file.
        if (in_array($type, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain', 'text/html'], true)
            && preg_match('/<svg[\s>]/i', $bytes) === 1
            && preg_match('/<script|\son\w+\s*=|javascript:/i', $bytes) !== 1) {
            return 'image/svg+xml';
        }

        return null;
    }
}
