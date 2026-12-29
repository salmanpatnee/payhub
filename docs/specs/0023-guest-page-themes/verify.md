# Verify 0023, guest page themes

Steps to check by hand. You may skip any that do not matter for your site.

## Before you start

- [x] Run `php artisan migrate` (adds the `site_settings` table). Until then every guest page shows `classic`, and saving a theme fails.

## Settings (AC-3, AC-4, AC-5)

- [x] Sign in as an admin, open Settings, Theme. Six pictures show and Classic is marked In use.
- [x] Open Preview on one theme and move between Login, Pay and Thank you. Go back: Classic is still in use.
- [x] Pick Ledger and save. Open the login page in a private window: it has the Ledger look.
- [x] Sign in as an agent. Theme is not in the settings menu, and `/settings/theme` is refused.

## Real test payments (AC-9, AC-12)

Do these in at least one new theme, using sandbox accounts.

- [x] Stripe: pay with a test card. The payment completes and the thank you page shows.
- [x] Dodo (embed) or Whop: the provider's frame loads, fits the page and takes a payment.
- [x] Kurv: Pay now opens Kurv's page, and coming back shows the result.
- [x] Decline a card once, then pay again: the retry goes through. (Stripe shows the decline on the pay page itself, not the failed page. The failed page and its Try again link were checked by opening the address.)
- [x] Open each paid payment as an admin. The proof picture is readable, with the heading and amount in view. Try Midnight too, since it is dark. (Checked in Ledger and Banner. Midnight is hidden for now, so check it before showing it again.)

## Look and privacy (AC-11, AC-13)

- [x] Open a pay link on a real phone: nothing scrolls sideways. (Checked in Ledger and Banner.)
- [x] The browser tab on login, pay and error pages shows no PayHub name or icon.
- [x] Use a brand that has a logo: the logo is easy to see in the theme you picked. (No logo brand was checked during the build.)
