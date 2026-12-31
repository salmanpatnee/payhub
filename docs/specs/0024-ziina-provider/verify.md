# Verify: Ziina payment provider · spec 0024

Last run: 2026-12-31, local (`https://payhub.test`), Ziina test mode, payment `VZT-001064`.
Verdict: **BLOCKED**. The main payment flow works, but the unticked steps were not run in the app.
A ticked box was seen working in the running app (or by the command shown).

## UI / manual

- [x] Add a Ziina account → saved, key encrypted in the database, key not shown on the edit page → AC-1
- [ ] Edit, deactivate and activate the account → each works → AC-1
- [ ] Change the key while a link is open → refused → AC-1
- [ ] Open the account pages as a non admin → 403 → AC-1
- [x] Save a payment in PKR on a Ziina account → `This Ziina account only accepts USD and GBP payments.` → AC-2
- [x] Save 0.54 USD → refused with the 0.55 minimum message → AC-15
- [x] Press Pay now → Ziina page shows the right amount and `{brand} #001064`, link expires in 1 hour → AC-3
- [x] Press Pay now again while the link is open → same link, still one saved row → AC-4
- [x] Ziina lookup times out on Pay now → no new link, fixed retry message → AC-4
- [ ] Two clicks at the same moment → one link → AC-4
- [ ] Ziina reports the old link `canceled` → a new link is made → AC-4
- [x] Pay with test card `4242` → payment Completed, success page shown → AC-5
- [ ] Notification is sent exactly once → AC-5
- [ ] Ziina returns a different amount or currency → stays pending, Sentry alert, attempt row → AC-6
- [x] Open the pay page with `ziina_return=failure` → "did not go through" message, payment pending → AC-9
- [ ] A failed or cancelled try on Ziina writes an attempt row and can be tried again → AC-9
- [x] Change the amount while a link is open → refused, amount unchanged → AC-10
- [ ] Change currency, account or brand, or delete, while a link is open → refused → AC-10
- [x] Paid test payment shows a test badge on the staff page and payments list → AC-11
- [ ] Test payment is not sent to the sales portal → AC-11
- [ ] Old test link paid after switching to real mode → does not complete → AC-11
- [x] Ziina shows on the pay page, success page, payment form, admin payment page with attempt log, payments filter, badge, dashboard and user account slots → AC-13
- [ ] Failed and unavailable pages, CSV export and central dashboard attempts show Ziina → AC-13
- [ ] Deleted, cancelled or moved payment paid on Ziina → not completed, alert raised → AC-14

## Commands

- [x] `php artisan test --parallel tests/Feature/ZiinaTest.php` → 17 passed
- [x] `POST /webhook/ziina/1` with a bad or missing signature → 401 → AC-7
- [ ] A real signed webhook from Ziina completes the payment, and a repeat changes nothing (needs staging) → AC-7
- [x] `php artisan schedule:list` → `ziina:sweep-stale-payments` every 10 minutes → AC-8
- [ ] With no webhook and the pay page closed, the sweep completes a paid link → AC-8
- [x] `php artisan ziina:register-webhook 1 --url=https://payhub.test --no-interaction` → `Nothing changed.` → AC-12
- [ ] Confirm the register command on staging → warning shown, secret saved only if Ziina accepts → AC-12

## Acceptance criteria coverage

- Met in the app: AC-2, AC-3, AC-15
- Partly seen: AC-1, AC-4, AC-5, AC-7, AC-8, AC-9, AC-10, AC-11, AC-12, AC-13
- Not run in the app: AC-6, AC-14

## Before live (from the spec follow up)

- [ ] On staging, confirm the real webhook body field names and signature.
- [ ] On staging, find out whether a `failed` link can still be paid.
