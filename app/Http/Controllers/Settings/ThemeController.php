<?php

namespace App\Http\Controllers\Settings;

use App\Enums\GuestTheme;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ThemeUpdateRequest;
use App\Models\Brand;
use App\Support\CurrentGuestTheme;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lets an admin pick and preview the theme of this site's guest pages (spec 0023).
 */
class ThemeController extends Controller
{
    /** The sample pages the preview can show; also the route's allowed values. */
    public const PREVIEW_PAGES = ['login', 'pay', 'thanks'];

    public function edit(): Response
    {
        return Inertia::render('settings/Theme', [
            'themes' => array_map(fn (GuestTheme $theme): array => [
                'value' => $theme->value,
                'label' => $theme->label(),
                'description' => $theme->description(),
            ], GuestTheme::selectable()),
            'current' => CurrentGuestTheme::get()->value,
        ]);
    }

    public function update(ThemeUpdateRequest $request): RedirectResponse
    {
        CurrentGuestTheme::save($request->theme());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme updated.')]);

        return to_route('theme.edit');
    }

    /**
     * Fixed sample content in a theme. Saves nothing and touches no payment; the theme comes from the
     * address, never from the saved row, and replaces the shared `guestTheme`.
     */
    public function preview(GuestTheme $theme, string $page): Response
    {
        $brand = Brand::query()->active()->orderBy('name')->first();

        return Inertia::render('theme-preview/Show', [
            'guestTheme' => $theme->value,
            'themeLabel' => $theme->label(),
            'page' => $page,
            'brand' => [
                'name' => $brand?->name ?? 'Sample brand',
                'slug' => $brand?->slug ?? 'sample-brand',
                'logo_url' => $brand?->logo_path ? asset('storage/'.$brand->logo_path) : null,
                'primary_color' => $brand?->primary_color ?? '#0F4C81',
                'secondary_color' => $brand ? $brand->secondary_color : '#C2410C',
            ],
            'payment' => [
                'reference_code' => 'SMP-000123',
                'service' => 'Website design',
                'package' => 'Business',
                'amount' => 125000,
                'currency' => 'usd',
                'client_name' => 'Sample Client',
                'client_email' => 'client@example.com',
                'paid_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
