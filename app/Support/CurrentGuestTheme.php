<?php

namespace App\Support;

use App\Enums\GuestTheme;
use App\Models\SiteSetting;
use Throwable;

/**
 * The theme this site uses on its guest pages (spec 0023). Any problem (no row, an unknown value, a missing
 * table, no database) gives the classic theme, so a theme can never stop a pay page from loading.
 */
class CurrentGuestTheme
{
    private const REQUEST_KEY = 'guest_theme.current';

    public static function get(): GuestTheme
    {
        $attributes = request()->attributes;

        if (! $attributes->has(self::REQUEST_KEY)) {
            $attributes->set(self::REQUEST_KEY, self::read());
        }

        return $attributes->get(self::REQUEST_KEY);
    }

    public static function save(GuestTheme $theme): void
    {
        SiteSetting::query()->updateOrCreate(['key' => SiteSetting::GUEST_THEME], ['value' => $theme->value]);

        request()->attributes->remove(self::REQUEST_KEY);
    }

    private static function read(): GuestTheme
    {
        try {
            $value = SiteSetting::query()->whereKey(SiteSetting::GUEST_THEME)->value('value');
        } catch (Throwable $e) {
            report($e);

            return GuestTheme::Classic;
        }

        return GuestTheme::tryFrom((string) $value) ?? GuestTheme::Classic;
    }
}
