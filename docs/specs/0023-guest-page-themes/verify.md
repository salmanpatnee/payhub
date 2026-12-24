# Verify 0023, guest page themes

Steps to check by hand. You may skip any that do not matter for your site.

## Before you start

- [ ] Run `php artisan migrate` (adds the `site_settings` table). Until then every guest page shows `classic`, and saving a theme fails.

## Settings (AC-3, AC-4, AC-5)

- [ ] Sign in as an admin, open Settings, Theme. Six pictures show and Classic is marked In use.
- [ ] Open Preview on one theme and move between Login, Pay and Thank you. Go back: Classic is still in use.
- [ ] Pick Ledger and save. Open the login page in a private window: it has the Ledger look.
- [ ] Sign in as an agent. Theme is not in the settings menu, and `/settings/theme` is refused.

## Real test payments (AC-9, AC-12)

Do these in at least one new theme, using sandbox accounts.

- [ ] Stripe: pay with a test card. The payment completes and the thank you page shows.
- [ ] Dodo (embed) or Whop: the provider's frame loads, fits the page and takes a payment.
- [ ] Kurv: Pay now opens Kurv's page, and coming back shows the result.
- [ ] Decline a card once: the failed page shows, and Try again works.
- [ ] Open each paid payment as an admin. The proof picture is readable, with the heading and amount in view. Try Midnight too, since it is dark.

## Look and privacy (AC-11, AC-13)

- [ ] Open a pay link on a real phone: nothing scrolls sideways.
- [ ] The browser tab on login, pay and error pages shows no PayHub name or icon.
- [ ] Use a brand that has a logo: the logo is easy to see in the theme you picked. (No logo brand was checked during the build.)
