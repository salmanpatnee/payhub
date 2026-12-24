<?php

namespace App\Support;

use App\Enums\GuestTheme;
use Illuminate\Foundation\Vite;
use Throwable;

/**
 * The font tags for a page (spec 0023): a guest page loads only its own theme's font, a staff page the
 * normal one. A font missing from the build falls back to the normal font, then to no font at all.
 */
class GuestFonts
{
    /**
     * @param  array{component?: string, props?: array<string, mixed>}  $page
     */
    public static function tags(array $page): string
    {
        $theme = GuestPage::matches($page['component'] ?? null)
            ? GuestTheme::tryFrom((string) data_get($page, 'props.guestTheme')) ?? GuestTheme::Classic
            : GuestTheme::Classic;

        try {
            return self::render($theme);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            return self::render(GuestTheme::Classic);
        } catch (Throwable) {
            return '';
        }
    }

    private static function render(GuestTheme $theme): string
    {
        $html = (string) app(Vite::class)->fonts($theme->fontAliases());

        // Vite writes absolute "/build/..." font addresses into the page; add the folder PayHub is served from.
        return str_replace('url("/build/', 'url("'.request()->getBasePath().'/build/', $html);
    }
}
