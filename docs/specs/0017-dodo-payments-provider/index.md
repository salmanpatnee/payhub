# 0017. Dodo Payments as the twelfth payment provider, with Dodo's hosted checkout opened by redirect

**Date**: 2026-12-04
**Status**: In Progress

## Summary

This spec adds Dodo Payments as the twelfth provider. PayHub's server creates a Dodo checkout session from the amount on its own payment record, and the client is sent to Dodo's hosted page to pay. A payment becomes `completed` only when Dodo's signed webhook says it succeeded and the amount matches exactly. Dodo is the legal seller (a "Merchant of Record"), so every payment needs a Dodo product behind it; each account holds one Pay What You Want, tax inclusive product per currency (USD and GBP) so the client always pays PayHub's amount.

## Requirements

**User stories**:
- As an admin, I want to add, test, activate and deactivate a Dodo account for a brand, paste its two product ids and webhook secret, and see plainly if the setup is wrong.
- As an agent, I want to create a USD or GBP payment link against an active Dodo account like any other provider.
- As a client, I want to agree to the terms, pay on Dodo's page with my email and country already filled in, and see a clear result.
- As the business, I want a payment marked paid only from Dodo's signed webhook with the exact amount, never from what the browser says.

**Acceptance criteria** (the contract, each criterion is IDed and independently checkable):
- **AC-1**: An admin can create, edit, activate, deactivate and test a Dodo account (`account_name`, `prefix` nullable, `api_key`, `webhook_secret` nullable, `environment` of `test_mode` or `live_mode`, `product_id_usd`, `product_id_gbp`, `is_active`), restricted to `role:admin`. `api_key` and `webhook_secret` are encrypted at rest, not mass assignable and never returned to the browser (only `has_api_key` and `has_webhook_secret` flags). A `dodo_test_` key is accepted only with `test_mode`, a `dodo_live_` key only with `live_mode`. The form shows the webhook URL `webhook/dodo/{id}` to copy into Dodo's dashboard (there is no register command). An account with payments cannot be deleted (`payments.dodo_account_id` uses `restrictOnDelete`), so a webhook URL never points at a missing account.
- **AC-2**: Test connection reads each saved product with `GET /products/{id}` and passes only when: the key works for the account's host; each product is one time, Pay What You Want and tax inclusive; the USD id is a USD product and the GBP id a GBP product; and each product's minimum price is at or below 50 cents or 30 pence. Any failure returns a fixed, plain admin message naming the product and the problem. Nothing is saved by the test.
- **AC-3**: A Dodo account has no currency lock. A payment against it may be `usd` or `gbp`; PKR is rejected, as for every provider except MPGS. `StorePaymentRequest`, `UpdatePaymentRequest` and `CurrencySupportResolver` treat Dodo like Whop and Revolut. `client_email` is required for Dodo payments. The payment's amount must be at least 50 cents (USD) or 30 pence (GBP) and at most `config('services.dodo.maximums')` (default 5,000,000 minor units; Dodo sets no maximum, so PayHub does), and the account must have a product id saved for the payment's currency, otherwise the request is refused with a plain message.
- **AC-4**: Dodo appears everywhere the eleven providers do: `PaymentProvider` enum, payment forms, agent account assignment (`user_payment_accounts`), `ProviderAccountTable`, CSV export, dashboard filters and "Accounts Today", provider badge, sidebar, `CentralSummary`, and the client Success, Failed and Unavailable pages. The pay route for a Dodo payment never falls through to the Stripe page. The `provider-parity-check` skill finds no gap.
- **AC-5**: The pay page of a Dodo payment shows PayHub's brand layout and the existing consent check first, then the amount and a "Pay now" button. Pay now calls the checkout endpoint, then the browser goes to the returned Dodo URL. No card fields are rendered and no Content Security Policy host is added.
- **AC-6**: The checkout endpoint `pay/{payment}/dodo/checkout` takes no amount, currency, product or account from the request. It returns 422 unless the payment's provider is Dodo, its status is `pending`, its account exists and is active, a consent record exists for the payment, the account has a product id for the currency, and the payment is not soft deleted or past its own `expires_at`. It creates a session with: `product_cart` of the account's product id for `Payment.currency`, quantity 1 and `amount` equal to `Payment.amount` cents; `billing_currency` equal to `Payment.currency`; `customer` email and name from the payment; `billing_address.country` only when it is a valid two letter code; `minimal_address: true`; `allowed_payment_method_types` of `credit`, `debit`, `apple_pay`, `google_pay`; `return_url` of the payment's pay page (https); and `metadata` keys `payhub_payment_uuid` (the payment UUID) and `payhub_reference` (the formatted reference code). No ZIP is sent and no field is locked. It returns `{url}` for a live session, or `{state:'waiting'}` as AC-7 describes.
- **AC-7**: One session exists per payment and is reused. After Dodo replies, PayHub saves the session id, the checkout URL and `dodo_session_expires_at` (Dodo's own expiry if its reply carries one, else the reply time plus `session_ttl_hours`). A session counts as live until that time plus `session_grace_seconds` (default 600), which covers clock differences. While live, the saved URL is returned. After that and while the payment is still `pending`, PayHub first reads the old session with `GET /checkouts/{id}` (read only, never writing status): if it already has a payment that is `succeeded` or `processing`, no new session is made and the endpoint returns 200 `{state:'waiting'}`; if the read fails, times out or returns an unknown `payment_status`, the endpoint fails closed with 502 and a fixed message and makes no new session; otherwise a new session replaces the saved one. One creation runs at a time per payment (`Cache::lock`, 30 second hold, 5 second wait, 409 if busy), and the payment and its session are read again inside the lock before anything is created. A named limiter `dodo-checkout` allows 10 requests per payment UUID per hour and 30 per IP per hour.
- **AC-8**: Once a payment has a session (`dodo_session_id` is not null), its amount, currency, account and brand are locked for good and a change is refused with a plain message; a different amount needs a new payment. Cancel and delete are refused while the session is live, and after it is not live only when the same read only look at the old session (AC-7) shows no payment that is `succeeded` or `processing`; if that read fails, they stay refused.
- **AC-9**: The client sees only PayHub's fixed messages, never Dodo text. When the browser returns from Dodo, `showDodo` reads the `status` query value on the server and passes a display only `returnStatus`: `succeeded` shows the waiting state, anything else shows a fixed "payment was not completed, try again" message. The return query never changes `Payment.status`, and `payment_id` and `email` in it are ignored. A `pending` Dodo payment that has a session always shows the waiting state, never Unavailable, even if its account was deactivated or the payment passed its own `expires_at`, because the client may have just paid.
- **AC-10**: The waiting state polls `pay/{payment}/dodo/status` every 3 seconds while the tab is visible. The endpoint only reads `Payment.status` (no Dodo call) and returns `state` only (`completed`, `waiting` or `unavailable`: `unavailable` means the payment is `cancelled`, `failed` or soft deleted, and a deactivated account still reads `waiting`), with a 60 per minute throttle. `completed` goes to the Success route. After 10 minutes of waiting the page shows a fixed "we are still confirming, do not pay again" message.
- **AC-11**: The route `webhook/dodo/{dodoAccount}` is excluded from CSRF, keeps the raw body, and verifies the Standard Webhooks signature (`webhook-id`, `webhook-timestamp`, `webhook-signature`; HMAC SHA256 of `{id}.{timestamp}.{body}` with the account secret after removing a `whsec_` prefix and base64 decoding; any one of several `v1,` signatures may match; compared with `hash_equals`) and rejects a timestamp outside `config('services.dodo.webhook_tolerance_seconds')` (default 300). It answers 401 until a `webhook_secret` is saved on the account. A valid delivery runs `HandleDodoWebhookJob` synchronously inside the request (`dispatchSync`, well under a second against Dodo's 30 second limit) and returns 200 only when it finishes; if the job throws, the route returns 500 so Dodo retries. `SendPaymentNotification` is sent after the commit and after the response.
- **AC-12**: `HandleDodoWebhookJob` inserts the `webhook-id` into `processed_dodo_events` (unique) inside the same database transaction as the status update, so a failed job leaves no event row and Dodo's retry is processed. It finds the payment by `metadata.payhub_payment_uuid`, including soft deleted payments, and falls back to matching the event's checkout session id to `dodo_session_id` when the metadata is missing. On `payment.succeeded` it requires a Dodo payment of the route's account whose `total_amount` equals `Payment.amount` and whose currency equals `Payment.currency` (case ignored). Only then does it set `completed`, save `dodo_payment_id`, and set `paid_at` from the event's paid time (else now). A mismatch leaves the payment `pending`, sends a Sentry event tagged `payment.provider=dodo` (grouped by reason, never by the unique reference) and writes an attempt row with reason `amount_mismatch` and outcome failed; its dedupe row is final, so a replay from Dodo does not reprocess it (the remedy is the runbook in `## Follow-up`). A soft deleted payment is never completed or restored: it gets an error log, a Sentry event and an attempt row. A payment that cannot be found gets an error log and a Sentry event, and the route still returns 200. `completed` is terminal; a success for a `cancelled` payment changes nothing and logs at error level. A webhook for a deactivated account is still processed.
- **AC-13**: `payment.succeeded`, `payment.failed` and `payment.cancelled` each write a row to the shared `payment_attempts` table through a new `DodoAttemptExtractor` and one line in `config/payment_attempts.php`. The event key is the `webhook-id`, and the row is written after the status transaction commits, for all three event types, including late events for an already completed payment. A mismatched success passes `reason: amount_mismatch` through the logger context so it is not logged as a success. Failed and cancelled never change `Payment.status`. `payment.processing` and every other event type return 200 after dedupe and are logged at info level only. No secret, key or card value reaches the log or the table.
- **AC-14**: `config/services.php` gets a `dodo` block: `hosts` per environment (`test_mode` `https://test.dodopayments.com`, `live_mode` `https://live.dodopayments.com`), `webhook_tolerance_seconds` (300), `session_ttl_hours` (24), `session_grace_seconds` (600), `lock_seconds` (30), `connect_timeout` (5), `timeout` (15), `ip_cap_per_hour` (30), `allowed_payment_methods`, `minimums` (USD 50, GBP 30) and `maximums` (5,000,000 each). Everything is read with `config()`, never `env()`. No `.env` secret is added, and no Content Security Policy change is made.
- **AC-15**: A staging check (Build plan step 10) confirms or corrects every item under **Open questions** in `## Follow-up` before merge to `master`. Any field or event name that differs is fixed in `DodoWebhookPayload` and `DodoClient`, the only places that know Dodo field names.

## Decision

**Chosen option**: Option 1: Dodo hosted checkout by redirect, a server created session per payment, and paid status from the signed webhook only.

PayHub creates the session with the amount from the `Payment` record and the payment UUID in `metadata`, once per payment, and redirects the client. Only a verified, deduplicated `payment.succeeded` with an exact amount match completes the payment. There is no scoped lookup exception: the one read of Dodo (the old session before a replacement) never writes status.

**Implementation skills**: `laravel-best-practices` (`.claude/skills/laravel-best-practices/`) · `inertia-vue-development` (`.claude/skills/inertia-vue-development/`) · `wayfinder-development` (`.claude/skills/wayfinder-development/`) · `pest-testing` (`.claude/skills/pest-testing/`) · `provider-parity-check` (`.claude/skills/provider-parity-check/`)

## Rationale

Reasoning and options: see `rationale.md`.

## Feature design

**Data model sketch** (one migration for the account table, one for the payment columns, one for processed events):

- `dodo_accounts`: `id`, `account_name`, `prefix` nullable, `api_key` (encrypted, hidden, not fillable), `webhook_secret` nullable (encrypted, hidden, not fillable), `environment` (`test_mode` or `live_mode`), `product_id_usd`, `product_id_gbp`, `is_active`, timestamps.
- `payments` new columns: `dodo_account_id` (foreign key, nullable, indexed, `restrictOnDelete`), `dodo_session_id` (nullable, indexed), `dodo_checkout_url` (text, nullable, never sent to page props), `dodo_session_expires_at` (timestamp, nullable), `dodo_payment_id` (nullable, unique, written only by the webhook job).
- `processed_dodo_events`: `id`, `webhook_id` (unique), `event_type`, timestamps.
- No attempts table: rows go to the shared `payment_attempts` table.

Relationships: `dodo_accounts` 1:N `payments`; `payments` 1:N `payment_attempts`. Agents reach an account through `user_payment_accounts`.

**State transitions**: `pending` to `completed` on a matching verified `payment.succeeded`. Dodo never sets `failed` in v1. A decline, cancel, processing event or return query leaves `pending` unchanged. `completed` is terminal.

**API surface**:

| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `dodo-accounts` (resource, no `show`), `activate`, `deactivate`, `test-connection` | GET/POST/PUT/DELETE/PATCH | account fields from AC-1 | rows with `has_api_key`, `has_webhook_secret`, never the secrets | `role:admin` | 403, 404, 422 |
| `pay/{payment}` and `pay/{payment}/{ref}` (new `showDodo` branch) | GET | payment UUID, optional return query `status` | Inertia page with brand, policies, amount, currency, `returnStatus` | public (UUID) | 404, redirect to Success when completed, Unavailable when not payable or account inactive |
| `pay/{payment}/dodo/checkout` | POST | none (UUID in path) | JSON `{url}` or `{state:'waiting'}` | public (UUID), limiter `dodo-checkout` | 409 busy, 422 not payable, no consent or past expiry, 429, 502 (Dodo error or guard read failed) |
| `pay/{payment}/dodo/status` | GET | payment UUID | JSON `{state}` | public (UUID), throttle 60 per minute | 404, 429 |
| `webhook/dodo/{dodoAccount}` | POST | raw body and the three signature headers | 200 after queueing | signature, CSRF excluded | 401, 404 |

**Value sourcing**:

| Action | Value produced / displayed | Source |
|---|---|---|
| Checkout | Dodo product id | the payment's account `product_id_usd` or `product_id_gbp`, chosen by `Payment.currency` |
| Checkout | `amount` | `Payment.amount` cents (never the request) |
| Checkout | `billing_currency` | `Payment.currency`, upper case |
| Checkout | customer email and name | `Payment.client_email`, `Payment.client_name` |
| Checkout | `billing_address.country` | `Payment.country` only when a valid two letter code, else omitted |
| Checkout | `allowed_payment_method_types` | `config('services.dodo.allowed_payment_methods')` |
| Checkout | `return_url` | `route('pay.show', $payment)`, must be https |
| Checkout | `metadata` keys `payhub_payment_uuid`, `payhub_reference` | `Payment.uuid` and `Payment::formattedReferenceCode()` |
| Checkout | API key and host | the payment's `dodo_accounts` row, key decrypted server side, host from `config('services.dodo.hosts.{environment}')` |
| Checkout | consent check | the existing `payment_consents` record |
| Checkout | session expiry | Dodo's expiry in the reply if present, else the reply time plus `config('services.dodo.session_ttl_hours')`, saved as `dodo_session_expires_at` |
| Checkout | whether a session is live | `dodo_session_expires_at` plus `config('services.dodo.session_grace_seconds')` against now |
| Checkout | whether to replace | session not live, `Payment.status` pending, and the read only `GET /checkouts/{id}` result (a failed read means no replacement) |
| Pay page | `returnStatus` | `status` query value read server side, display only |
| Test connection | product facts | `GET /products/{id}` (type, Pay What You Want, tax inclusive, currency, minimum price) |
| Test connection | minimum allowed | `config('services.dodo.minimums')` |
| Form validation | minimum amount | `config('services.dodo.minimums')` by currency |
| Form validation | maximum amount | `config('services.dodo.maximums')` by currency |
| Status | state shown | `Payment.status` only |
| Webhook | account and secret | route `{dodoAccount}` row, `webhook_secret` decrypted |
| Webhook | which payment | UUID in the event `metadata`, checked against the route's account |
| Webhook | amount and currency checked | event `total_amount` and currency compared to `Payment` |
| Webhook | idempotency key | `webhook-id` header |
| Webhook | `paid_at` | the event's paid time, else `now()` |
| Webhook | fallback payment match | the event's checkout session id against `payments.dodo_session_id` |
| Webhook | timestamp window | `config('services.dodo.webhook_tolerance_seconds')` |

**Key invariants**:
- Only a verified, deduplicated `payment.succeeded` with matching account, amount and currency ever sets `completed`. The browser, the return query, the checkout reply and the poll never do.
- A session never uses an amount, currency, product or account from the request.
- Each payment has at most one live session, and once a session exists its amount, currency, account and brand never change.
- A new session is made only after the old one is past expiry plus grace and a successful read of it shows no payment succeeded or processing; a failed read means no new session.
- `completed` is terminal. The API key and webhook secret are never logged, stored in a URL or returned.
- Amounts are integer minor units everywhere. Any Dodo value PayHub does not recognize is logged and ignored, and never fails a payment update.

**Security model**:
- Account management is `role:admin` only. Pay, checkout and status routes are public but scoped by the unguessable payment UUID. The webhook is protected by the signature and the timestamp window.
- **Compliance scope is PCI DSS.** Dodo's own page collects the card, so the target is SAQ A (to confirm with Dodo or an assessor).
- Dodo is the legal seller and appears on the client's card statement and receipts; it pays out net of tax and fees and can hold funds. This is a business risk the engineer accepted, not a code risk. Chargebacks stay with PayHub's business.
- Checkout abuse is limited by the limiter, the lock and the one live session rule. Raw Dodo text goes to logs for operators only; clients see fixed strings (AC-9).
- Audit trail: `dodo_session_id`, `dodo_payment_id`, `processed_dodo_events` and the attempt rows.
- Money taken while the payment stays `pending` (an amount mismatch, or a success on a cancelled or deleted payment) raises a Sentry event; the remedy is a refund in Dodo's dashboard (runbook in `## Follow-up`).

**Configuration required**:
- `config/services.php` `dodo` block (AC-14). No new `.env` variable: the API key and webhook secret live encrypted per account.
- Composer package `dodopayments/client` (the official PHP SDK, PHP 8.1 or later), wrapped by `DodoClient`.
- In Dodo, per account: two one time, Pay What You Want, tax inclusive products (USD and GBP, minimum at or below 50 cents or 30 pence); an API key with `checkout_sessions:write` and `products:read` and an empty or server only IP allowlist; a webhook pointing at `webhook/dodo/{id}` with `payment.succeeded`, `payment.failed`, `payment.processing` and `payment.cancelled`, whose secret is pasted into PayHub.
- `public/build` is committed, so rebuild with `npm run build` after the page changes.

**Critical test scenarios**:
- Happy path: create a USD and a GBP payment, pay with `4242424242424242` on Dodo's sandbox page, the signed `payment.succeeded` completes it with the exact amount, verifies **AC-6**, **AC-11**, **AC-12**.
- Failure case: a `payment.succeeded` whose `total_amount` differs stays `pending` with a Sentry event and an attempt row, verifies **AC-12**.
- Failure case: a repeated `webhook-id` changes nothing, and a failed job leaves no event row, verifies **AC-12**.
- Failure case: an expired session with a succeeded old session makes no new session, verifies **AC-7**.
- Failure case: the guard read fails, and the endpoint returns 502 with no new session, verifies **AC-7**.
- Failure case: the job throws, so the route returns 500 and leaves no event row; the retry then completes the payment, verifies **AC-11**, **AC-12**.
- Failure case: a success for a soft deleted payment is not completed and raises an error log, a Sentry event and an attempt row, verifies **AC-12**.
- Failure case: the decline card `4000000000000002` writes a failed attempt row and leaves `pending`, verifies **AC-13**.
- Auth/permission: a non admin cannot reach `dodo-accounts`; a bad signature or stale timestamp gets 401; checkout without consent gets 422, verifies **AC-1**, **AC-6**, **AC-11**.
- Edge: edits to amount, currency, account or brand are refused for good once a session exists; cancel and delete are refused while it is live or the read shows a payment in flight, verifies **AC-8**.

## Build plan

Order follows the Tracer Bullet approach (no build approach is recorded in `AGENTS.md` or a scope header, so this is a noted default): a thin end to end thread to the sandbox first, then thicken.

1. **Step 0, SDK check**: require `dodopayments/client`, confirm it can create a checkout session with the fields in AC-6 and retrieve a product and a checkout session; if not, wrap Laravel's `Http` client instead behind the same `DodoClient`. Satisfies **AC-6**, **AC-15**.
2. Migrations, `DodoAccount` model and factory, `ProcessedDodoEvent`, the `PaymentProvider::Dodo` case, the `config/services.php` block and the `config/payment_attempts.php` line. Satisfies **AC-1**, **AC-4**, **AC-14**.
3. Admin account CRUD (delete refused while payments exist), request classes, `activate`, `deactivate`, `test-connection`, and the Vue admin pages. Satisfies **AC-1**, **AC-2**.
4. `DodoClient` (the only SDK user), checkout endpoint, lock, limiter, `showDodo` pay page, and redirect, run once against the sandbox. Satisfies **AC-5**, **AC-6**, **AC-7**.
5. Webhook route, `DodoWebhookSignature`, `DodoWebhookPayload`, `HandleDodoWebhookJob` dispatched synchronously, dedupe, completion with a lookup that includes soft deleted payments, `paid_at`, and the payment notification after the commit. Satisfies **AC-11**, **AC-12**.
6. Return state, status poll and waiting UI, plus Success and Failed pages. Satisfies **AC-9**, **AC-10**.
7. `DodoAttemptExtractor` and the failed, cancelled and mismatch rows. Satisfies **AC-12**, **AC-13**.
8. Permanent edit lock, the cancel and delete rule, and expired session replacement with the grace period and the fail closed read only guard. Satisfies **AC-7**, **AC-8**.
9. Currency, minimum, maximum and `client_email` rules in the request classes, then the parity sweep (forms, assignment, CSV, dashboard, badge, sidebar, `CentralSummary`) with `provider-parity-check`. Satisfies **AC-3**, **AC-4**.
10. Pest tests for every scenario above, then the staging check: answer the Open questions, fix names in `DodoWebhookPayload` and `DodoClient`. Satisfies **AC-15** and verifies all.

## Consequences

**Positive**:
- Reuses the signed webhook only rule with no scoped exception, the same as Whop.
- Redirect needs no Content Security Policy change and does not touch the Apple Pay domain file.
- The client always pays PayHub's exact amount, and a mismatch can never complete a payment.

**Negative / tradeoffs**:
- Every account needs two products set up by hand in Dodo, and an admin who switches tax inclusive off breaks every payment until fixed (the amount check stops them, it does not repair them).
- The payout is lower than the payment by tax and fees, so PayHub totals will not match bank deposits.
- A missed webhook leaves a paid payment `pending` until Dodo retries (8 attempts over about 27 hours) or an admin replays it; there is no lookup fallback by design.
- A new dependency (`dodopayments/client`) on the money path, and the client's ZIP is still asked for on Dodo's page.
- Money can be taken while the payment stays `pending` (an amount mismatch, or a success on a cancelled or deleted payment); the fix is a manual refund in Dodo's dashboard, noticed through a Sentry alert.
- A payment with a session can never change amount, currency, account or brand, so a wrong amount means a new payment.
- Dodo's name appears on client statements, and chargebacks stay with the business.

**Neutral**:
- The provider count becomes twelve, so `AGENTS.md` wording ("eleven providers") and the parity reviewer need updating after the build.
- Embed (inline) checkout and a read only resolver are deliberately left out and can be added later by a new spec.

## Follow-up

**Open questions** (answered by the staging check, AC-15; none tested yet because the webhook has not been received):
- [ ] The `payment.succeeded` payload: the exact field names for the payment id, `total_amount`, currency and `metadata`, and that `metadata` is copied from the session.
- [ ] Do Dodo's retried and replayed webhooks carry a fresh `webhook-timestamp`? If not, the 5 minute window rejects every retry and `webhook_tolerance_seconds` must widen.
- [ ] After a declined payment, can the client retry on the same session link, and does a later success still send `payment.succeeded`?
- [ ] Does `GET /checkouts/{id}` show `payment_status` for a processing payment, and what values does it use?
- [ ] Do Apple Pay and Google Pay appear on the hosted page with `allowed_payment_method_types` set, and does 3DS complete and return?
- [ ] Does `dodopayments/client` support the calls in AC-6 and AC-2 and its timeouts, or must `DodoClient` use `Http`?
- [ ] Tax outside the US on live: does a tax inclusive Pay What You Want product keep `total_amount` equal to the sent amount for every country?
- [ ] The values Dodo puts in the `status` return query, whether the session reply carries an expiry, and the name of the event's paid time field.
- [ ] Ask Dodo in writing: confirm acceptance for the agency's use (the engineer reports approval), which SAQ type applies to redirect, GBP and non US card fees, and what appears on client statements.

**Tools**:
- [ ] Recommended, not installed: Dodo's MCP server (`https://mcp.dodopayments.com/mcp`, signs in with OAuth) for docs search, connected to a test mode account only. Add `MCP servers: dodopayments (recommended)` to `AGENTS.md` when connected. Declined for now: the generic `dodo-payments` skill (not tuned to Laravel).

**Runbook**:
- [ ] Write a short runbook in `docs/` for money taken but payment left `pending`: find the Dodo payment from the Sentry event, refund it in Dodo's dashboard, create a new payment link. Add a Sentry alert rule on `payment.provider=dodo` events for an amount mismatch, a deleted or cancelled payment, or an unknown payment.

**Docs**:
- [ ] After the build, `/sync` should update `AGENTS.md` (twelve providers, a Dodo paragraph, the `provider-parity-check` wording) and add Dodo to `docs/agent.md`.
