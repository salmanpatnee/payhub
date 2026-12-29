<?php

namespace App\Enums;

/**
 * The themes for pages people see without signing in (spec 0023). Each value is also the folder name
 * under resources/js/layouts/guest and the picture name under public/images/themes.
 */
enum GuestTheme: string
{
    case Classic = 'classic';
    case Ledger = 'ledger';
    case Midnight = 'midnight';
    case Banner = 'banner';
    case Steps = 'steps';
    case Poster = 'poster';

    /** Themes kept in the code but not offered in Settings for now. A site already using one keeps it. */
    private const HIDDEN = [self::Midnight, self::Steps, self::Poster];

    /**
     * The themes an admin can pick.
     *
     * @return list<self>
     */
    public static function selectable(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $theme): bool => ! in_array($theme, self::HIDDEN, true),
        ));
    }

    public function label(): string
    {
        return match ($this) {
            self::Classic => 'Classic',
            self::Ledger => 'Ledger',
            self::Midnight => 'Midnight',
            self::Banner => 'Banner',
            self::Steps => 'Steps',
            self::Poster => 'Poster',
        };
    }

    /**
     * The font names this theme needs, as listed in vite.config.ts.
     *
     * @return list<string>
     */
    public function fontAliases(): array
    {
        return match ($this) {
            self::Classic => ['instrument-sans'],
            self::Ledger => ['ibm-plex-sans', 'ibm-plex-mono'],
            self::Midnight => ['sora'],
            self::Banner => ['bricolage-grotesque', 'figtree'],
            self::Steps => ['dm-sans'],
            self::Poster => ['archivo'],
        };
    }
}
