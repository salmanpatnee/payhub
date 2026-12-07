# Verify: Dodo Payments provider · spec 0017 · updated 2026-12-04
_Steps derived from spec 0017 acceptance criteria. `/check verify` runs these; `/test` locks the durable ones. Pest coverage already exists in `tests/Feature/Dodo*Test.php` and `tests/Feature/Admin/DodoAccountManagementTest.php`; the staging steps below need a real Dodo test mode account._

## UI / manual
- [ ] Admin: Admin menu > Dodo Accounts > Add account, paste a `dodo_test_` key, pick Test mode, add the USD and GBP product ids, press Test connection → "Connected successfully" → AC-1, AC-2
- [ ] Admin: pick Live mode with a `dodo_test_` key → error "This is a test key" → AC-1
- [ ] Admin: edit the saved account → key and secret fields are blank, only the "has key" mask shows, the webhook URL ends in `/webhook/dodo/{id}` → AC-1
- [ ] Admin: set a product to not Pay What You Want in Dodo, Test connection → message names the product and the problem → AC-2
- [ ] Admin: try to delete an account that has payments → refused with a plain message → AC-1
- [ ] Admin and agent (with a Dodo slot): New payment form lists the Dodo account, USD and GBP both selectable, PKR refused → AC-3, AC-4
- [ ] New payment: client email empty → "Client email is required for Dodo payments." → AC-3
- [ ] New payment: amount 0.49 USD or 0.29 GBP → refused; 50,000.01 → refused → AC-3
- [ ] Client: open the pay link → brand layout, consent box, amount, Pay now; no card fields → AC-5
- [ ] Client: Pay now with consent → browser goes to Dodo's hosted page with email and country filled in → AC-5, AC-6
- [x] Client: pay with `4242424242424242` on the sandbox page → return to PayHub shows "We are confirming your payment" then the Success page → AC-9, AC-10 (staging, 2026-12-05, reported by you)
- [ ] Client: cancel on Dodo's page and return → "Your payment was not completed. Please try again." and Pay now still works → AC-9
- [x] Client: decline card `4000000000000002` → payment stays pending, admin payment page shows a failed attempt row → AC-13 (staging, 2026-12-05)
- [ ] Admin: payment page, CSV export, dashboard filter and "Accounts Today" all show the Dodo account and payment id → AC-4
- [ ] Admin: edit amount, currency, account or brand of a payment that already has a session → refused → AC-8
- [ ] Admin: delete a payment whose session is still live → refused → AC-8

## Commands
- [x] `php artisan test --parallel --filter=Dodo` → 76 pass → AC-1 to AC-13
- [x] `php artisan migrate` on the dev DB → `dodo_accounts`, `processed_dodo_events` and the five `payments.dodo_*` columns exist → AC-1
- [x] `php artisan route:list --path=dodo` → checkout, status, webhook, and the admin resource routes → AC-6, AC-10, AC-11
- [ ] Send a webhook with a wrong signature to `/webhook/dodo/{id}` → 401; stale timestamp → 401 → AC-11
- [ ] Replay a real Dodo `payment.succeeded` from the dashboard → payment `completed` once, repeat replay changes nothing → AC-12
- [ ] Pay an amount that Dodo reports differently (tax exclusive product) → payment stays `pending`, Sentry event tagged `payment.provider=dodo` → AC-12

## Staging check, Open questions (AC-15)
- [x] Real `payment.succeeded` body (staging, 2026-12-05: all names match, `total_amount` 10000 int, `currency` "GBP", `metadata` copied from the session, `checkout_session_id` present): field names for payment id, `total_amount`, currency, `metadata`; metadata copied from the session → fix `DodoWebhookPayload` if different
- [ ] Do retried or replayed webhooks carry a fresh `webhook-timestamp`? If not, widen `webhook_tolerance_seconds`
- [x] After a declined payment, can the client retry on the same session link? No (staging, 2026-12-05): Dodo shows "Payment Failed" and returns to the failed URL, so checkout now replaces a session whose payment failed. A later success on the new session does send `payment.succeeded` (Dodo delivery log, 2026-12-05: `payment.failed` 07:33:11, then `payment.succeeded` 07:33:58).
- [ ] Does `GET /checkouts/{id}` return `payment_status` for a processing payment, and with which values? (`DodoSessionGuard` treats `succeeded` and `processing` as in flight, `null`, `failed`, `cancelled`, `requires_payment_method` as free, everything else as unknown and fails closed)
- [x] 3DS (staging, 2026-12-05, with 3D Secure on in Dodo settings: the Visa and Mastercard test cards both completed and returned to Success, reported by you). Still to check: do Apple Pay and Google Pay show with `allowed_payment_method_types` set?
- [ ] Does the checkout reply carry an expiry field (`expires_at` is read if present)?
- [ ] Values Dodo puts in the `status` return query (seen: `failed`), and the name of the event's paid time field (none in the body: `data.created_at` is 10 s before the paid time, so the code uses top level `timestamp`; fine) (`created_at`, then `timestamp`, is read today)
- [ ] Tax outside the US on live: does a tax inclusive Pay What You Want product keep `total_amount` equal to the sent amount?
- [ ] Ask Dodo in writing: acceptance for the agency's use, SAQ type for redirect, GBP and non US card fees, statement descriptor

## Acceptance-criteria coverage
- AC-1 … admin steps, `DodoAccountManagementTest` · AC-2 … Test connection steps · AC-3 … New payment steps, `DodoPaymentFormTest` · AC-4 … parity steps · AC-5 … Client pay steps · AC-6 … Pay now step, `DodoCheckoutTest` · AC-7 … `DodoCheckoutTest` (reuse, grace, guard, fail closed) · AC-8 … edit and delete steps · AC-9 … return steps · AC-10 … Success step, status poll test · AC-11 … signature steps, `DodoWebhookTest` · AC-12 … replay and mismatch steps · AC-13 … decline step · AC-14 … `config/services.php` dodo block (no `.env`, no CSP change) · AC-15 … staging check section
