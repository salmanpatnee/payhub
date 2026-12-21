<?php

namespace App\Services\CentralBrands;

use App\Models\Brand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Pulls Central's brand list into the local brands table (spec 0022, AC-4 to AC-8).
 * Never deletes a brand, never writes to Central, never logs the token.
 */
class SyncBrandsFromCentral
{
    private const PAUSE_KEY = 'central:brands:paused_until';

    public function __construct(
        private readonly FetchCentralBrands $fetch,
        private readonly CheckBrandsReply $check,
        private readonly DownloadCentralLogo $download,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('central.brands.url')) && filled(config('central.brands.token'));
    }

    /**
     * @return array{ok: bool, line: string}  one fixed line, safe to print or log
     */
    public function run(): array
    {
        $pausedUntil = (int) Cache::get(self::PAUSE_KEY, 0);

        if ($pausedUntil > time()) {
            return ['ok' => false, 'line' => 'Brand sync: paused because Central asked us to slow down. Nothing changed.'];
        }

        $baseUrl = rtrim((string) config('central.brands.url'), '/');

        if (! str_starts_with(strtolower($baseUrl), 'https://')) {
            return $this->refused(new BrandSyncRefused('Brand sync: CENTRAL_BRANDS_URL must be an https address. Nothing changed.', isError: true));
        }

        try {
            $rows = ($this->check)(($this->fetch)($baseUrl, (string) config('central.brands.token')));
            $counts = $this->apply($baseUrl, $rows);
        } catch (BrandSyncRefused $e) {
            return $this->refused($e);
        } catch (Throwable $e) {
            // Never put the exception message in a log line: it could carry request details.
            report($e);
            Log::warning('Brand sync: failed while saving. Nothing changed.');

            return ['ok' => false, 'line' => 'Brand sync: failed while saving. Nothing changed.'];
        }

        return [
            'ok' => true,
            'line' => sprintf(
                'Brand sync: %d created, %d updated, %d logos downloaded, %d local brands missing from Central.',
                $counts['created'], $counts['updated'], $counts['logos'], $counts['missing'],
            ),
        ];
    }

    /** @return array{ok: bool, line: string} */
    private function refused(BrandSyncRefused $e): array
    {
        if ($e->pauseSeconds !== null) {
            Cache::put(self::PAUSE_KEY, time() + $e->pauseSeconds, $e->pauseSeconds);
        }

        $e->isError ? Log::error($e->getMessage()) : Log::warning($e->getMessage());

        return ['ok' => false, 'line' => $e->getMessage()];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, logos: int, missing: int}
     */
    private function apply(string $baseUrl, array $rows): array
    {
        $existing = Brand::query()->get()->keyBy('slug');

        // 1. Write new logo files first, so a live page never points at a missing file.
        $newLogos = [];
        $newFiles = [];

        foreach ($rows as $row) {
            $local = $existing->get($row['slug']);
            $logoUrl = $row['logo_url'] ?? null;

            if ($logoUrl === null || $logoUrl === '') {
                continue;
            }

            if ($local !== null && $local->logo_hash !== null && $local->logo_hash === ($row['logo_hash'] ?? null)) {
                continue;
            }

            $path = ($this->download)($baseUrl, $logoUrl, $row['logo_hash'] ?? null);

            if ($path === null) {
                Log::warning('Brand sync: a logo was skipped (bad host, size, type, hash or network). The old logo stays.', ['slug' => $row['slug']]);

                continue;
            }

            $newLogos[$row['slug']] = ['path' => $path, 'hash' => $row['logo_hash']];
            $newFiles[] = $path;
        }

        // 2. One transaction for every row.
        $created = $updated = 0;
        $oldFiles = [];

        try {
            DB::transaction(function () use ($rows, $existing, $newLogos, &$created, &$updated, &$oldFiles) {
                foreach ($rows as $row) {
                    $local = $existing->get($row['slug']);
                    $values = [
                        'name' => $row['name'],
                        'website_url' => $row['website_url'] ?? null,
                        'primary_color' => $row['primary_color'],
                        'secondary_color' => $row['secondary_color'] ?? null,
                        'archived_at' => $row['archived'] ? ($local?->archived_at ?? now()) : null,
                    ];

                    if (isset($newLogos[$row['slug']])) {
                        $values['logo_path'] = $newLogos[$row['slug']]['path'];
                        $values['logo_hash'] = $newLogos[$row['slug']]['hash'];
                    } elseif (($row['logo_url'] ?? null) === null || $row['logo_url'] === '') {
                        $values['logo_path'] = null;
                        $values['logo_hash'] = null;
                    }

                    if ($local === null) {
                        Brand::create($values + ['slug' => $row['slug']]);
                        $created++;

                        continue;
                    }

                    if (array_key_exists('logo_path', $values) && $local->logo_path !== null && $local->logo_path !== $values['logo_path']) {
                        $oldFiles[] = $local->logo_path;
                    }

                    $local->fill($values);

                    if ($local->isDirty()) {
                        $local->save();
                        $updated++;
                    }
                }
            });
        } catch (Throwable $e) {
            // A failed transaction leaves no new logo file behind.
            Storage::disk('public')->delete($newFiles);

            throw $e;
        }

        // 3. Delete replaced files only after the commit.
        if ($oldFiles !== []) {
            Storage::disk('public')->delete($oldFiles);
        }

        // 4. A local brand missing from the reply is never changed, only named once.
        $missing = $existing->keys()->diff(array_column($rows, 'slug'))->values();

        if ($missing->isNotEmpty()) {
            Log::info('Brand sync: local brands missing from Central: '.$missing->implode(', '));
        }

        return ['created' => $created, 'updated' => $updated, 'logos' => count($newLogos), 'missing' => $missing->count()];
    }
}
