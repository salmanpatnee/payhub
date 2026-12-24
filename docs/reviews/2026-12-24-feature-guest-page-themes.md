# Review, feature/guest-page-themes, 2026-12-24

**Reviewed by**: Claude Sonnet 5.6 (author on Claude Opus 5.6)
**Scope**: 87 changed files (public/build left out), feature/guest-page-themes against staging (merge base 4e8ddc5f), plus the ticked boxes in verify.md
**Verdict**: Approve with nits

## Summary

This adds six themes for the pages people see without signing in, and a settings page where an admin picks one. The work is clean and careful. Payment logic, amounts, status, webhooks and CSP are not touched. I found no blockers and no majors. There are some small layout and look problems, and some hand checks are still open.

## Minor

### 🟡 Paddle frame is wider than the form on small phones, `resources/js/lib/paddleEmbed.ts:112`
**Problem**: The Paddle frame has a fixed smallest width of 312px. At a 360px screen the space inside the form is about 288px in midnight and banner, 286px in steps and 296px in ledger. Classic has 312px and poster has 320px.
**Why it matters**: The frame sticks out past the white card by a few pixels. In midnight the part that sticks out sits on the dark page. The page itself should not scroll sideways at 360px. This goes against AC-13 on many common phones.
**How sure**: Confirmed by adding up the padding in the layout files. Not seen in a browser. The runtime check did not open a Paddle page.
**Suggested fix**: On small screens, give the form less side padding in those four themes, or let the frame use the full card width. Then open a Paddle pay page at 360px in each theme.

### 🟡 Themed inputs lose the red error border, `resources/css/guest-themes.css:6`
**Problem**: The themed input rule sets the whole border with high priority. It beats the normal red border that shows when a field is marked invalid.
**Why it matters**: In the five new themes, the NMI "Name on card" field (`NmiPaymentForm.vue:494`) no longer turns red when it is wrong. The error text below still shows.
**How sure**: Confirmed in the CSS and the Input component. Not seen in a browser.
**Suggested fix**: Add a themed rule for invalid inputs that keeps the red border.

### 🟡 A very pale button color gives a button with no visible edge, `resources/js/lib/brandPalette.ts:68`
**Problem**: In the new themes every button takes the brand's second color. The text on it stays readable, but nothing checks the button against the white card around it. Outline buttons use the same color as their border (`guest-themes.css:21`).
**Why it matters**: With a white or very light second color, the Pay button looks like plain text, and outline buttons such as "Check again" have no visible border. Card form buttons used the main color before, so these brands may not have noticed this.
**How sure**: Confirmed in code. It depends on real brand colors. The spec asks for this color, so this is a gap in the rule more than a coding error.
**Suggested fix**: When the button color is close to white, add a dark border, or use a darker border for outline buttons.

## Nits

* ⚪ `resources/js/lib/guestPage.ts:23`, when a signed in user reaches the Error page by clicking inside the staff panel, there is no full reload. The PayHub tab icon stays and the theme font is not loaded. A fresh page load is correct.
* ⚪ `app/Http/Middleware/HandleInertiaRequests.php:42`, the theme is read from the database on every web request, including status polls. A lazy closure would read it only when a page needs it.
* ⚪ `app/Support/CurrentGuestTheme.php:38`, errors are caught and not logged. A broken table would make the site quietly show classic with no clue why.
* ⚪ `resources/views/app.blade.php:28`, guest pages no longer link an Apple touch icon. iPhones can still pick up `/apple-touch-icon.png` on their own when someone adds the page to the home screen. Not tested.

## Open question, not a finding

The runtime check saw no saved proof picture about 14 seconds after the first Clover payment, while later visits uploaded within 5 seconds. I could not find a cause in this change. One possible reason is that the first capture has to fetch font files that are not cached yet. That is only a guess. To check it, open the success page with an empty cache in midnight and poster, and watch when the upload request starts.

## Strengths

* The theme can never break a pay page. A missing row, a bad value, a missing table and a missing font all fall back safely, and each has a test.
* The pay page logic stays in one copy. The layout reads the theme once, so an open card form is never rebuilt.
* The readable text helper in `brandPalette.ts` always has a safe answer, because either white or black passes on any color.
* Success, Failed and Unavailable now share one headline, order code and receipt, which removes a lot of copied code.
* The settings, save and preview routes are admin only, the value is checked against the enum, and the preview uses sample data only.

## Test coverage

`GuestThemeTest.php` and `WorldpayCheckoutTest.php` pass (77 tests). They cover the fallbacks, roles, preview, all 13 pay pages in all six themes, the hidden app name, error pages and fonts.

The colors, layouts, reload rule and proof picture have no automated test, because the project has no JavaScript test runner. These still need hand checks. `verify.md` still has these open: real test payments in a new theme (Stripe, Dodo or Whop, Kurv, a declined card), the proof picture, a real phone, a brand with a logo, and the agent check. Build step 5 in the spec is also not ticked.

## What was not read closely

The design mockups, the theme pictures, `rationale.md` and the built files in `public/build`.
