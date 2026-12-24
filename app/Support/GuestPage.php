<?php

namespace App\Support;

/**
 * Which Inertia pages are guest pages and what their browser tab says before the scripts load (spec 0023).
 * Keep the list the same as resources/js/lib/guestPage.ts.
 */
class GuestPage
{
    public static function matches(?string $component): bool
    {
        return $component === 'Error'
            || str_starts_with((string) $component, 'auth/')
            || str_starts_with((string) $component, 'ClientPayment/')
            || str_starts_with((string) $component, 'theme-preview/');
    }

    /**
     * @param  array{component?: string, props?: array<string, mixed>}  $page
     */
    public static function title(array $page): string
    {
        $brand = data_get($page, 'props.brand.name');

        return match (true) {
            is_string($brand) && $brand !== '' => $brand,
            str_starts_with($page['component'] ?? '', 'auth/') => 'Log in',
            default => 'Error',
        };
    }
}
