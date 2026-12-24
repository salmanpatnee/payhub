# 0023. Themes for guest pages

**Date**: 2026-12-24
**Status**: In Progress

## Summary

Every PayHub site looks the same today. This adds six ready made themes for the pages people see without signing in: login, pay, thank you, failed, unavailable and error pages. An admin picks one theme per site on a new settings page and can preview it first. On brand pages the theme changes the layout and the brand keeps its own colors and logo. The staff panel does not change, and guest pages stop showing the PayHub name.

## Requirements

**User stories**:
- As an admin, I want to pick a theme for this site so that our sites do not all look alike.
- As an admin, I want to preview a theme so that I do not surprise clients.
- As a client, I want the pay page to show the brand I am paying, in its own colors, and to work exactly as before.

**Acceptance criteria** (the contract):
- **AC-1**: There are six themes: `classic` (today's look), `ledger`, `midnight`, `banner`, `steps`, `poster`. Each sets its own layout and font, plus its own colors on pages that have no brand.
- **AC-2**: One theme is saved per site, in that site's database. With nothing saved, an unknown value, a missing table or a database error, the site uses `classic` and the page still loads.
- **AC-3**: An admin can open Settings, Theme, see all six with a picture and name, see which one is in use, and save another. The next full page load on any guest page uses it, with no deploy or cache clear.
- **AC-4**: Agents and account users get 403 on the theme page, the save and the preview. A signed out visitor is sent to login. A value that is not one of the six is refused with a validation error and nothing is saved.
- **AC-5**: Preview opens a new tab with sample login, pay and thank you pages in the chosen theme. It saves nothing, creates no payment, contacts no payment provider, and its forms do nothing.
- **AC-6**: The theme applies to every page that uses `AuthLayout` (login, two factor, confirm password, verify email, register), every page that uses `PaymentLayout` (all 13 providers, plus Success, Failed and Unavailable) and `Error.vue`.
- **AC-7**: Brand pages take their colors from the brand's `primary_color` and `secondary_color` in every theme. In the five new themes, every button PayHub draws on a brand page uses `secondary_color`, or `primary_color` when it is empty. In `classic` each button keeps the color it has today. Buttons drawn by a provider (NMI, Whop, Paddle, Dodo embed and the wallet buttons) are not restyled. Brand pages show the brand logo, or the brand name when there is no logo.
- **AC-8**: In the five new themes, text on a brand color, button text included, stays readable (contrast of at least 4.5 to 1) for any brand color, light or dark.
- **AC-9**: Payment behavior is the same in every theme for all 13 providers: consent, card fields, wallets, 3DS, waiting states, polling, card lock and fixed messages. No payment service, webhook, resolver or CSP host changes.
- **AC-10**: Changing the theme while a client has a pay page open never rebuilds that open page. The new theme shows on their next page.
- **AC-11**: Guest pages never show the word PayHub or the PayHub icon, in any theme: not in the page, the browser tab title, the tab icon or the page data. This also holds right after logging out or when a session runs out, and the staff panel gets its normal font, title and icon right after logging in. Login pages show no logo at all.
- **AC-12**: The proof screenshot on the thank you page works in every theme on desktop and phone: not blank, not cut off, and showing the order code and all receipt rows.
- **AC-13**: Every theme works from 360 px wide with no sideways scrolling. On a phone the amount due shows above the card form. Animations respect the reduced motion setting.
- **AC-14**: Error pages (403, 404, 500, 503) use the saved theme, and fall back to `classic` when the database is down.
- **AC-15**: A guest page downloads only its own theme's font.
- **AC-16**: After deploy, a site that has not picked a theme looks as it does today, apart from AC-11.

**Out of scope**: the staff panel, emails, themes made or edited by admins, a theme per brand, a history of theme changes, and moving form fields inside provider frames.

## Decision

**Chosen option**: Option 1: themes in code, with one saved choice per site.

Each theme is a set of Vue layout files plus a small entry in a list. The database stores only the name of the chosen theme. The pages themselves keep one copy of their logic and are placed inside whichever layout is active.

**Implementation skills**: `inertia-vue-development`, `tailwindcss-development`, `laravel-best-practices`, `pest-testing` (in the project's installed skills), and `imprint` or `frontend-design` for the visual work if wanted.

**Design source**: the approved mockups are in [designs/](designs/), one file per theme and page. They are also on the design canvas "Guest page themes". Take sizes, spacing, fonts and corner sizes from these files. `{{brand}}` and `{{button}}` in them stand for the brand's two colors.

## Rationale

Reasoning and options: see [rationale.md](rationale.md).

## Feature design

**Data model sketch**:

New table `site_settings`:

| Column | Type | Rules |
|---|---|---|
| `key` | string(64) | primary key |
| `value` | string(255) | nullable |
| `created_at`, `updated_at` | timestamps | |

One row is used: `key = guest_theme`. No link to any other table. The table starts empty, which means `classic`.

**Server pieces**:
- `App\Enums\GuestTheme` (string enum) with the six values, `label()`, `description()` and `fontAliases()`.
- `App\Models\SiteSetting`.
- `App\Support\CurrentGuestTheme::get(): GuestTheme`. Reads the row once per request, with no cache store. Any database error or unknown value returns `Classic` and never throws.
- `HandleInertiaRequests` shares `guestTheme`. The shared `name` is removed for all pages: its only reader is the unused `AuthSplitLayout.vue`, which is deleted with it.
- The error handler in `bootstrap/app.php` passes `guestTheme` to `Error` itself, because an unknown address never runs the shared data middleware. The local `/dev/errors/{status}` route passes it too.
- `App\Support\GuestFonts` returns the font tags for a theme. If a font is missing from the built files, `Vite::fonts()` throws, so this catches it, reports it once and returns the `classic` font, or no font tags if that fails too.

**API surface** (web routes, all with `auth`, `verified` and `role:admin`):

| Endpoint | Method | Key inputs | Key outputs | Key errors |
|---|---|---|---|---|
| `/settings/theme` (`theme.edit`) | GET | none | page `settings/Theme`: `themes[]` (value, label, description), `current` | 403 not admin |
| `/settings/theme` (`theme.update`) | PUT | `theme`: string, required, one of the enum | redirect back with a success toast | 403, 422 unknown theme |
| `/settings/theme/preview/{theme}/{page}` (`theme.preview`) | GET | `theme`: enum, `page`: `login`, `pay` or `thanks` | page `theme-preview/Show` with sample data | 403, 404 unknown theme or page |

**Theme list**:

| Theme | Login layout | Pay layout | Thank you layout | Font | Login colors |
|---|---|---|---|---|---|
| `classic` | today's centered card, without the icon | today's side panel | today's | Instrument Sans | today's |
| `ledger` | narrow paper sheet | one invoice sheet: item table and total on top, form below | receipt with a Paid stamp | IBM Plex Sans, IBM Plex Mono | `#0B5D4B` on `#E4EBE8` |
| `midnight` | dark page, heading left, white card right | dark page, white form card left, order panel right | large heading left, white receipt right | Sora | `#6EE7C8` on `#0D1424` |
| `banner` | color band with the card over its edge | band with the amount, card over its edge | band with the heading, receipt over its edge | Bricolage Grotesque, Figtree | `#6B1D52` on `#FBF6F9` |
| `steps` | form left, circle artwork right | numbered path: order, pay, receipt | same path, all ticked | DM Sans | `#1D4ED8` on `#FFFFFF` |
| `poster` | yellow half with a very large title, form right | full width amount block, order and form below | color half with a large heading, receipt right | Archivo | `#FFE047` and `#111111` |

**Front end structure**:
- `resources/js/layouts/guest/{theme}/` holds `AuthTheme.vue`, `PayTheme.vue` and `ErrorTheme.vue` for each theme.
- `AuthLayout.vue`, `PaymentLayout.vue` and `Error.vue` stay as the entry points and pick the theme's file. `PaymentLayout` keeps its present props (`brand`, `payment`, `provider`, `wide`, `tight`), so the provider pages keep their structure. Their only edits are button colors and the `headline` slot, both below.
- Theme files are normal imports, not loaded later. Some provider pages mount card fields as soon as the page opens, and a layout that arrives late would leave them with nowhere to mount.
- The layout reads the theme once when it is created and does not react to later changes (AC-10). The page slot appears exactly once in each layout.
- `PaymentLayout` gains an optional `headline` slot. Success, Failed and Unavailable put their icon, title and short text there and the rest in the main slot, so a theme can place them side by side. `classic` shows both in one column, as now.
- Headline text takes its colors from `--guest-heading` and `--guest-subtext`, set by each layout, with today's colors as the fallback. The confetti moves into the headline with the checkmark. On a phone, Success scrolls to the headline, not to the receipt.
- Buttons PayHub draws use `--guest-button` and `--guest-button-text`, with each button's present color as the fallback. The new themes set both and `classic` sets neither. This edits the forms or buttons for Stripe, Square, Revolut, Viva, Clover, MPGS, Authorize.net, Kurv, Worldpay and Dodo redirect, plus "Try again" on `Failed.vue`.
- Shared parts move to `resources/js/components/guest/`: `BrandMark.vue` (logo or name), `TrustNote.vue` (SSL text and "Powered by", all 13 providers) and one money formatter.
- `resources/js/lib/brandPalette.ts` works out tints, dark shades and readable text colors from the two brand colors and returns plain hex CSS variables. It does not use CSS `color-mix`, so older phones and the screenshot tool get plain colors. When brand colored text on white is too pale, it returns dark ink instead.
- The form always sits on a white or near white surface. Provider frames and the pages' own gray text rely on that. The inner width is at least 512 px, or 672 px with `wide`, when the screen allows.
- The order of items inside the form (consent, button, policy links) stays as each provider page has it, even where a mockup differs.
- Each layout root has `data-guest-root`. `pageRootFrom` in `paymentProof.ts` uses it first. The class names `.receipt-card`, `.receipt-row`, `.trust-row`, `.ring` and `.tick` stay, because the capture relies on them.
- Login themes set `--primary`, `--ring` and `--radius` on their root, so the existing inputs and buttons follow the theme.

**Payment states in the new themes**:
- The status pill (Pending, Paid, Failed) stays, inside the order details. `ledger` shows Paid as its stamp.
- An empty field is hidden with its label. With no order code, the short form of the payment id is used, as now. With no payment at all, the whole order area is hidden and only the brand and headline show.
- The green tick shows only for a paid payment. Failed keeps its red icon and cancelled or expired keeps its gray one, on a white circle where the background is dark or colored.
- `steps` ticks all three steps only when paid. On failed, step 1 is ticked and step 2 shows the failed icon. On cancelled, expired or no payment, the path is hidden and the page is one plain card.

**Preview content**:
- `theme-preview/Show` has no layout from `app.ts` or `ssr.ts`. It places fixed sample content inside the real theme layouts and never uses the real `Login.vue`, `Pay.vue` or `Success.vue` (`Success.vue` uploads a screenshot when it opens).
- Its controller sends `guestTheme` from the address, which replaces the shared value for both the layouts and the fonts.
- Sample payment: order code `SMP-000123`, service `Website design`, package `Business`, 125000 minor units in `usd`, provider `stripe`, client `Sample Client`, `client@example.com`, dated today. Login shows username, password, remember me and the button. Pay shows card number, expiry, security code, consent and the button. All inputs and buttons are disabled.
- A small bar at the top links the three pages and is not part of the theme.

**Titles, icon and fonts**:
- `resources/js/lib/guestPage.ts` has `isGuestPage(component)`: `auth/`, `ClientPayment/`, `theme-preview/` and `Error`. Inertia's title callback gets only the title, so `app.ts` keeps the current component name (from the first page data, then from Inertia's `navigate` event) and leaves the app name off for guest pages. `ssr.ts` reads it from `page.component`.
- Login, logout and a session running out change the page without a full reload, so the font, icon and title would stay from the old page. `app.ts` therefore does one `window.location.reload()` when a `navigate` event moves between an `auth/` page and a staff page, in either direction. Moves between two `auth/` pages, pay pages and `Error` never reload.
- In `app.blade.php` the starting title of a guest page is the brand name, else `Log in` for `auth/`, else `Error`. The tab icon is blank (`data:,`). The reload above brings the normal ones back in the staff panel.
- Replace the leftover names: the 503 text in `Error.vue`, the fallback brand name and slug in `PaddleCheckoutLinkController` (use `Payment` and `payment`), and in `WorldpayPaymentController` both the client message and the `config('app.name')` fallback sent to Worldpay's page (use `Payment`).
- Fonts are added in `vite.config.ts` with the existing `bunny()` helper and served from our own build. The root view gets its font tags from `GuestFonts`, using the `guestTheme` in the page data. Rebuild and commit the assets with every step that adds a font. Staff pages and `classic` load Instrument Sans.

**Value sourcing**:

| Action | Value | Source |
|---|---|---|
| Any guest page | active theme | `site_settings.value` where `key = guest_theme`, else `classic` |
| Theme page | names and descriptions | `GuestTheme::label()` and `description()` |
| Theme page | pictures | `public/images/themes/{theme}.webp`, screenshots of the finished pay pages, loaded through `withBase()` |
| Pay and result pages | colors, logo, name | the payment's brand (`brandProps`) |
| Pay and result pages | amount, order code, service, package | the existing `payment` page props |
| Pay page | text color on a brand color | worked out in `brandPalette.ts` |
| Login and error pages | colors | the theme's own file |
| Preview | brand | first brand by name that is not archived, else a fixed sample (`Sample brand`, `#0F4C81`, `#C2410C`) |
| Preview | payment details | the fixed sample listed under Preview content |
| Preview | theme | the address, never the saved row |

**Key invariants**:
- The theme never decides amount, currency, account, provider or status.
- The theme name comes only from the enum, both when saving and when reading.
- A theme problem, a missing font included, never stops a guest page from loading.
- A theme lays out content. It holds no payment logic and makes no requests.

**Security model**: only `admin` can view, preview or save. Guests can see which theme name is active, which is harmless. PCI: card fields, provider frames and scripts are untouched, no third party script or font host is added, and the CSP stays as it is. The Authorize.net form keeps its `sentry-block` wrapper.

**Critical test scenarios**:
- Happy path: admin saves `midnight`, then login and a Stripe pay page both carry `midnight`, verifies **AC-3**, **AC-6**
- Every provider: a pay page for each of the 13 providers loads with each theme name, verifies **AC-6**, **AC-9**
- Failure: the table is missing or the value is unknown, and login, pay and 404 pages load as `classic`, verifies **AC-2**, **AC-14**
- Missing font: a theme font absent from the built files still gives a working pay page, and every `fontAliases()` value is in the committed font list, verifies **AC-2**, **AC-15**
- Error pages: `Error` is not used in the `testing` environment, so these tests switch the environment to `production` first. By hand, use `/dev/errors/{status}`, verifies **AC-14**
- Login and logout: from `midnight` to the staff panel and back, checking font, title and icon each way, verifies **AC-11**
- Permission: agent and account users get 403 on all three routes, verifies **AC-4**
- Name check: guest responses do not contain `PayHub` in the title or page data, verifies **AC-11**
- Brand colors: white, yellow, mid gray and black brands all give readable text, verifies **AC-8**
- By hand: a real test payment in each theme for one embedded provider (Stripe), one wide frame (Dodo embed or Whop) and one redirect provider (Kurv), checking the saved proof picture, verifies **AC-9**, **AC-12**

## Build plan

No build approach is on record, so this uses thin end to end slices: one new theme all the way through first, then the rest.

1. [x] Add the `site_settings` migration, model, `GuestTheme` enum and `CurrentGuestTheme`, with tests for every fallback, satisfies **AC-1**, **AC-2**
2. [x] Share `guestTheme`, pass it to the error page, and turn `AuthLayout`, `PaymentLayout` and `Error.vue` into entry points with today's look moved into `classic`. Check nothing looks different, satisfies **AC-6**, **AC-10**, **AC-14**, **AC-16**
3. [x] Remove the PayHub name and icon from guest pages, including page data, the title rule and the reload between login and staff pages, satisfies **AC-11**
4. [x] Add the shared parts, `brandPalette.ts`, the `headline` slot with its colors and confetti, the button color variables in the provider forms, and `data-guest-root`. Check `classic` still looks the same, satisfies **AC-7**, **AC-8**, **AC-12**, **AC-16**
5. [ ] Build `ledger` fully: login, pay, results in every payment state, error, font with its fallback, phone sizes and proof picture. Test a real payment (built and checked, only the real payment is left), satisfies **AC-1**, **AC-2**, **AC-7**, **AC-9**, **AC-12**, **AC-13**, **AC-15**
6. [x] Build the Theme settings page, save route and preview, satisfies **AC-3**, **AC-4**, **AC-5**
7. [x] Build `midnight`, `banner`, `steps` and `poster` the same way, one at a time, satisfies **AC-1**, **AC-8**, **AC-12**, **AC-13**, **AC-15**
8. [x] Check all 13 providers in all six themes, make the six pictures, and run a last front end build, satisfies **AC-3**, **AC-6**, **AC-9**
9. [x] Update `docs/agent.md` and the pay page `AGENTS.md`, satisfies **AC-6**

## Consequences

**Positive**:
- Sites can look different with one click, with no code change per site.
- A new site is ready to use, because `classic` is the default.
- Adding a theme later touches only its own files, one enum value, one font entry and one picture.

**Negative / tradeoffs**:
- Any later change to a guest layout must be checked in six themes.
- With ten sites and six themes, some sites will still share a theme.
- Several provider forms get a small button color edit, so each needs a test payment.
- Logging in and out loads the page one extra time.
- Fields and buttons drawn by providers look much the same in every theme.
- All six layouts ship in the page's script, which adds a little weight.
- The theme name and any PayHub text inside the built scripts can still be found by someone reading the source.

**Neutral**:
- One small extra database read per page.
- The blank tab icon replaces the PayHub icon on guest pages.

## Follow-up

- [ ] Decide which theme each live site should use, once this is on `master`.
- [ ] The Settings, Appearance page does nothing now, because light mode is forced. Consider removing it so it is not confused with Theme.
- [ ] `BrandPaymentPreview.vue` is no longer used. Remove it or reuse parts of it for the preview.
