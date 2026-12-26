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

    public function description(): string
    {
        return match ($this) {
            self::Classic => 'The original look: a brand color side panel with the form next to it.',
            self::Ledger => 'One paper invoice sheet with the order on top and the form below.',
            self::Midnight => 'A dark page with a white form card and the order beside it.',
            self::Banner => 'A wide color band with the amount and a card over its edge.',
            self::Steps => 'A numbered path: review the order, pay, get the receipt.',
            self::Poster => 'Very large type, sharp corners and a full width amount.',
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
