# Verify: Paddle payment provider · spec 0019 · updated 2026-12-14
_Steps derived from spec 0019 acceptance criteria. `/check verify` runs these; `/test` locks the durable ones._

## UI / manual
- [ ] Sign in as admin, open Paddle Accounts, add an account with a `pdl_sdbx_apikey_` key, a `test_` client token, a product id and environment `sandbox` → saved, key never shown again, only "has key" flags on Edit → AC-1
- [x] Add an account with a `pdl_sdbx_apikey_` key and environment `live` → refused with a plain message; same for a `test_` token on `live` → AC-1
- [x] Press Test connection on a saved sandbox account → "Connected successfully"; with a wrong product id → "The product was not found"; with a wrong key → "Wrong key" → AC-2
- [ ] On Edit, copy the webhook URL and the default payment link; the link is `<site>/paddle/checkout` (check on a folder install such as `/payhub`) → AC-1, AC-6
- [x] Try to delete an account that has a payment → refused with "Cannot delete an account that has payments" → AC-1
  - Run 2026-12-14: pressed Delete in the confirm dialog; the page stayed on the list and the account still exists (1 row in the database). The toast text "Cannot delete an account that has payments" was gone before I could read it, so the wording is checked only in the controller.
- [x] As admin create a USD payment on the Paddle account with no client email → refused ("Client email is required for Paddle payments") → AC-3
- [x] Create a payment below 70 cents (or 55 pence) → refused with a minimum message; above 50,000.00 → refused with a maximum message → AC-3
- [ ] Create a PKR payment against a Paddle account → refused → AC-3
- [x] Create a GBP payment on the same Paddle account (no currency lock) → saved → AC-3
- [ ] As an agent with a Paddle slot for USD, create a payment → it lands on that account → AC-4
- [x] Open the pay link of a Paddle payment → brand layout and consent box show first; no Paddle request is made before consent (Network tab shows no call to `/paddle/checkout` until consent is recorded) → AC-5, AC-7
  - Note 2026-12-14: the consent box is pre ticked (`consent = ref(true)` in `PayPaddle.vue`), so consent is recorded on page load, before any Paddle call. Decide if the spec wants it untouched.
- [x] After consent, the Paddle frame opens inline with the email prefilled and locked; no discount or tax id field → AC-5
- [ ] Pay with card `4242 4242 4242 4242` in the sandbox → page switches to "We are confirming your payment", then to the Success page once the webhook arrives → AC-5, AC-9, AC-10, AC-12
  - Partly run 2026-12-14 (local, sandbox): card paid, page showed "We are confirming your payment", Paddle txn `completed` and `captured`. The switch to the Success page needs the webhook, so finish it on staging.
- [x] Reload the pay page before paying → the frame mounts again on the same transaction (same `txn_` id in the admin payment page) → AC-9
- [ ] Pay with the decline card `4000 0000 0000 0002` → status stays pending, the admin attempt log shows a failed row → AC-14
- [x] Open `<site>/paddle/checkout?_ptxn=<txn id>` → redirects to that payment's pay page; with an unknown id → Unavailable page → AC-6
- [x] Edit a payment that already has a Paddle transaction and change the amount, currency, account or brand → refused with the "already opened" message → AC-8
- [ ] Delete a pending Paddle payment that has a transaction → the Paddle transaction is cancelled first, then the payment is deleted; delete a paid one → refused ("being confirmed") → AC-8
- [x] Admin payment page of a Paddle payment shows the Paddle transaction id, the attempt log and a "Frame events" card after a stall → AC-4, AC-14, AC-15
- [x] CSV export, dashboard filter, Accounts Today, payments filter, sidebar link and provider badge all show Paddle → AC-4

## Commands
- [x] `php artisan route:list --name=paddle` → 15 routes: admin account CRUD and test, `paddle/checkout`, `pay/{payment}/paddle/{checkout,status,event}`, `webhook/paddle/{paddleAccount}` → AC-1, AC-6, AC-7, AC-10, AC-11
- [x] POST a `transaction.completed` body with a valid `Paddle-Signature` to `webhook/paddle/{id}` with the exact total and currency → 200, payment `completed`, `paid_at` set from `occurred_at`; send the same `event_id` again → 200, no change → AC-11, AC-12
- [x] POST the same body with a wrong secret, a stale timestamp (over 300 seconds) or no secret saved on the account → 401 → AC-11
- [ ] POST a `transaction.completed` with a different total, a different currency, or for a soft deleted or cancelled payment → 200, payment unchanged, Sentry event tagged `payment.provider=paddle`, attempt row with the reason → AC-13
- [x] POST `transaction.payment_failed`, `transaction.canceled`, `adjustment.created` → 200, payment status unchanged, one attempt row each → AC-14
- [ ] Make the webhook job throw (for example, break the database write) → route answers 500 and no `processed_paddle_events` row remains → AC-11, AC-12
- [x] `php artisan paddle:cancel-expired-transactions` with an expired pending Paddle payment that has a transaction → the transaction is cancelled in Paddle, the payment status is untouched → AC-8
- [x] `php artisan schedule:list` → includes `paddle:cancel-expired-transactions` every 10 minutes → AC-8
- [x] POST `/pay/{uuid}/paddle/checkout` twice (and in parallel) → the same `transactionId` both times, one transaction in Paddle → AC-7
- [x] POST `/pay/{uuid}/paddle/checkout` without a consent record → 422; for a non Paddle payment → 422; 11th call in an hour → 429 → AC-7
- [x] GET `/pay/{uuid}/paddle/status` for a soft deleted payment → `{"state":"unavailable"}`, not 404 → AC-10
- [x] POST `/pay/{uuid}/paddle/event` with an unknown event name → 422; with a listed name → 204 and a `paddle_page_events` row → AC-15
- [x] Response headers of a Paddle pay page include the Paddle hosts in `script-src`, `frame-src` and `connect-src`; another provider's pay page does not → AC-16

## Value sourcing checks (vary the input and compare)
- [x] Create a USD payment of 100.00 and a GBP payment of 100.00 on the same account → each Paddle transaction carries the matching `currency_code` and `unit_price` (never the request) → AC-7
- [x] Tamper the request body of `/paddle/checkout` with an `amount` and a `currency` → ignored; the transaction uses the Payment record → AC-7
- [ ] Pay as a payer with a non US country (EU or UK) in the sandbox → the webhook `details.totals.total` equals the sent amount (this blocks merge if not) → AC-16
  - Seen 2026-12-14 with a Pakistan payer: Paddle total `10000` = amount sent (USD 100.00). Still needs an EU or UK payer on staging.
- [ ] Replay a webhook from Paddle's dashboard → the retry carries a fresh timestamp and is accepted → AC-11

## Acceptance-criteria coverage
- AC-1 … covered by steps on account create, key and token mode checks, delete refusal · AC-2 … Test connection steps · AC-3 … currency, minimum, maximum and client email steps
- AC-4 … agent slot, admin page, CSV, filters, badge, sidebar steps · AC-5 … pay page consent, frame, prefill steps · AC-6 … default link steps
- AC-7 … consent, repeat, tamper, rate limit steps · AC-8 … edit lock, delete, expiry command, schedule steps · AC-9 … reload and confirming steps
- AC-10 … status poll and soft deleted steps · AC-11 … signature, stale, 500 steps · AC-12 … completion, duplicate, throw steps
- AC-13 … mismatch, deleted, cancelled, wrong account steps · AC-14 … failed, canceled, adjustment attempt rows · AC-15 … frame event steps · AC-16 … CSP and staging check steps

## Run log 2026-12-14 (`/check verify`, local sandbox, Claude in Chrome)
- Passed and ticked: route list (15), schedule entry, webhook 401 on wrong secret, stale timestamp and no saved secret, completed with exact total then duplicate, `payment_failed` / `canceled` / `adjustment.created` leave status alone, status poll for a deleted payment, frame opens with email prefilled.
- Also seen but left unticked (part of a larger step): mismatch total and currency stay `pending`; checkout without consent and for a non Paddle payment give 422; unknown frame event gives 422; Paddle hosts in `script-src`, `frame-src` and `style-src` on the Paddle page and none on a Stripe page (`connect-src` not read in full).
- Finding: PD-001057 showed "confirming" because its Paddle transaction was already paid (captured 2026-12-12), so Paddle.js sent `checkout.completed` on load. Not a bug.
- Webhook steps move to staging (the local site gets no webhook): Success page switch, decline card `4000 0000 0000 0002`, replay with a fresh timestamp, frame events card, job throw gives 500, deleted and cancelled payment mismatch.
- Second run 2026-12-14 (local sandbox, same day): reload before paying remounts the frame on the same `txn_` id; parallel and repeated checkout calls return one `transactionId`; the 11th call in an hour gives 429 (page shows "Too many attempts"); tampered `amount` and `currency` ignored (USD 100.00 and GBP 100.00 transactions carry the Payment record values); listed frame event gives 204 and a `paddle_page_events` row; CSP `connect-src` has the sandbox Paddle hosts; `paddle:cancel-expired-transactions` cancelled a draft transaction in Paddle and left the payment `pending` (answers the open draft question); a `transaction.completed` for a soft deleted payment gives 200 with one attempt row. Cancelled payment status and the Sentry tag were not checked.
- Third run 2026-12-14 (local, admin signed in, Claude in Chrome): Live with a sandbox key and token is refused with inline messages and Save is disabled, nothing saved; Test connection gives "Connected successfully", "The product was not found. Check the product id and the environment." (saved product id swapped for a moment, then restored) and "Wrong key. Paddle did not accept this API key for the chosen environment." (fake key on the unsaved form); the Edit page shows the webhook URL and default payment link `https://payhub.test/paddle/checkout` and the key only as dots; "Client email is required for Paddle payments", "A Paddle payment must be at least $0.70." and "A Paddle payment cannot be more than $50,000.00." refuse the form and create nothing; a GBP 100.00 payment (PD-001059) saved on the same account and its frame opens in GBP; editing its amount is refused ("This payment link was already opened by the client...") and the stored amount stays 10000; deleting it cancelled the Paddle transaction first (`canceled` in Paddle) and then soft deleted the payment; the sidebar has Paddle Accounts, and the payments list shows the Paddle badge and a Paddle provider filter.
- Fourth run 2026-12-14 (webhook steps skipped on purpose): browser timings on a fresh payment show consent (`/consent`) first, then `/paddle/checkout`, then the Paddle frame; `/paddle/checkout?_ptxn=<known txn>` gives 302 to that payment's pay page and an unknown id shows the Unavailable page; a posted `timed_out` event shows as a "Frame events" card ("Payment form did not load in time") on the admin page, next to the Paddle transaction id and the "Payment attempts" section (attempt rows come from the webhook, so a failed row waits for staging); the CSV export row has provider Paddle, account name and the `txn_` id; the dashboard Provider filter lists Paddle and "By Payment Provider or Account (Today)" shows "Paddle · paddle".
- FAIL found: deleting a pending Paddle payment whose transaction is already paid (here PD-001058) is refused, but the toast says "Paddle could not be reached to cancel this payment, so it was not deleted. Try again." instead of "This payment is being confirmed by Paddle and cannot be deleted." Paddle answers `transaction_invalid_status_change`, which is missing from `PaddleException::isNotCancellable()`, so the code takes the failure path and also sends a `cancel_failed` event to Sentry. The delete stays blocked (fails closed). Fix: add that code to the list, then retick the second half of the delete step.
- Left unticked, not webhook: the PKR refusal (the form offers no PKR for Paddle), the agent slot step (needs an agent login), the folder install link, the "add sandbox account" save (needs a real key), and the second half of the delete step (see FAIL).
- Skipped as webhook related (staging): 4242 card to Success page, decline card, mismatch and Sentry tag, job throw 500, non US payer total, replay.
