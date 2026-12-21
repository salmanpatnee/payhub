<?php

namespace App\Services\CentralBrands;

/**
 * Pure checks on Central's reply (spec 0022, AC-3). One bad row refuses the whole reply.
 * Unknown keys are ignored. Logo fields are checked later, per logo, so a bad logo never stops a sync.
 */
class CheckBrandsReply
{
    /**
     * @param  array<string, mixed>  $reply
     * @return list<array<string, mixed>>
     */
    public function __invoke(array $reply): array
    {
        if (($reply['contract_version'] ?? null) !== 'v1') {
            throw new BrandSyncRefused('Brand sync: Central reply has an unsupported contract version. Nothing changed.');
        }

        $brands = $reply['brands'] ?? null;

        if (! is_array($brands) || ! array_is_list($brands)) {
            throw new BrandSyncRefused('Brand sync: Central reply has no brand list. Nothing changed.');
        }

        $seen = [];

        foreach ($brands as $row) {
            if (! is_array($row) || ! $this->rowIsValid($row) || isset($seen[$row['slug']])) {
                throw new BrandSyncRefused('Brand sync: Central reply has an invalid brand row. Nothing changed.');
            }

            $seen[$row['slug']] = true;
        }

        return $brands;
    }

    /** @param  array<string, mixed>  $row */
    private function rowIsValid(array $row): bool
    {
        $slug = $row['slug'] ?? null;
        $name = $row['name'] ?? null;
        $primary = $row['primary_color'] ?? null;
        $secondary = $row['secondary_color'] ?? null;
        $website = $row['website_url'] ?? null;

        return is_string($slug) && strlen($slug) <= 255 && preg_match('/^[a-z0-9-]+$/D', $slug) === 1
            && is_string($name) && mb_strlen($name) >= 1 && mb_strlen($name) <= 255
            && is_string($primary) && $this->isColor($primary)
            && ($secondary === null || (is_string($secondary) && $this->isColor($secondary)))
            && ($website === null || (is_string($website) && strlen($website) <= 2048 && filter_var($website, FILTER_VALIDATE_URL) !== false))
            && is_bool($row['archived'] ?? null);
    }

    private function isColor(string $value): bool
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/D', $value) === 1;
    }
}
