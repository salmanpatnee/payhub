# 0019. Paddle as the thirteenth payment provider, with Paddle's inline checkout on PayHub's pay page

**Date**: 2026-12-11
**Status**: Accepted

## Summary

This spec adds Paddle as the thirteenth provider. PayHub's server creates a Paddle transaction from the amount on its own payment record, and Paddle's checkout form opens inside PayHub's pay page. A payment becomes `completed` only when Paddle's signed `transaction.completed` webhook arrives and the total and currency match exactly. Paddle is the legal seller (a "Merchant of Record"), so every charge sits on one Paddle product per account, priced tax inclusive so the client pays exactly PayHub's amount. Only USD and GBP are supported (no PKR).

## Requirements

**User stories**:
- As an admin, I want to add, test, activate and deactivate a Paddle account, paste its API key, client token, webhook secret and product id, and see plainly if the setup is wrong.
- As an agent, I want to create a USD or GBP payment link against an active Paddle account like any other provider. The account is picked the same way as for Whop and Dodo (form value `paddle:{id}`, agent slots in `user_payment_accounts` per currency).
- As a client, I want to agree to the terms, pay inside PayHub's page with my email and country already filled in, and see a clear result.
- As the business, I want a payment marked paid only from Paddle's signed webhook with the exact amount, never from what the browser says.

**Acceptance criteria** (the contract, each criterion is IDed and independently checkable):
- **AC-1**: An admin can create, edit, activate, deactivate and test a Paddle account (`account_name`, `prefix` nullable, `api_key`, `webhook_secret` nullable, `client_token`, `environment` of `sandbox` or `live`, `product_id`, `is_active`), restricted to `role:admin`. `api_key` and `webhook_secret` are encrypted at rest, hidden, not mass assignable and never returned to the browser (only `has_api_key` and `has_webhook_secret` flags). A `pdl_sdbx_apikey_` key is accepted only with `sandbox`, a `pdl_live_apikey_` key only with `live`, and a `client_token` starting `test_` only with `sandbox`, `live_` only with `live`. The form shows two values to copy into Paddle: the webhook URL `webhook/paddle/{id}` and the default payment link (AC-6). An account with payments cannot be deleted (`payments.paddle_account_id` uses `restrictOnDelete`).
- **AC-2**: Test connection reads the saved product with the API (`GET /products/{id}`) and passes only when the key works for the account's host and the product exists and is active. A key or `client_token` prefix that does not match the environment fails the test. Any failure returns a fixed, plain admin message naming the problem. Nothing is saved by the test.
- **AC-3**: A Paddle account has no currency lock. A payment against it may be `usd` or `gbp`; PKR is rejected. `StorePaymentRequest`, `UpdatePaymentRequest` and `CurrencySupportResolver` treat Paddle like Whop and Dodo. Changing a payment's provider clears every `paddle_*` column (no stale ids). `client_email` is required for Paddle payments. The amount must be at least `config('services.paddle.minimums')` (default 70 cents, 55 pence, from the sandbox; confirmed on live in AC-16) and at most `config('services.paddle.maximums')` (default 5,000,000 minor units), otherwise the request is refused with a plain message.
- **AC-4**: Paddle appears everywhere the twelve providers do: `PaymentProvider` enum, payment forms, agent account assignment (`user_payment_accounts`), `ProviderAccountTable`, CSV export, dashboard filters and "Accounts Today", provider badge, sidebar, `CentralSummary`, and the client Success, Failed and Unavailable pages. The pay route for a Paddle payment never falls through to the Stripe page. The `provider-parity-check` skill finds no gap. The parity checklist also names: the CSV provider transaction id column (`paddle_transaction_id`), search by transaction id, the admin payment page link and lock notice, the edit form lock UI, factories and seeders, Wayfinder routes, policy and resource. The Failed page can only show for a `failed` or `cancelled` payment set by an admin or another path, because Paddle never sets `failed`.
- **AC-5**: The pay page of a Paddle payment shows PayHub's brand layout and the existing consent check first. After consent it calls the checkout endpoint (AC-7), then mounts Paddle's inline checkout in a frame on the page through `resources/js/lib/paddleEmbed.ts` (the only file that knows the `@paddle/paddle-js` package, pinned). The calls are fixed: `Paddle.Environment.set('sandbox')` on a sandbox account only; `Paddle.Initialize` once per page with the account's `client_token` and an event callback; then `Paddle.Checkout.open` with the `transactionId`, `settings` of `displayMode` inline, `frameTarget`, `allowLogout` false (the prefilled email cannot be changed), `showAddDiscounts` false and `showAddTaxId` false (the total cannot change), and `customer` of the client's email and country only. No `successUrl` is passed, so Paddle never redirects past the waiting state. The client's name cannot be prefilled (Paddle.js takes only email, address and business), so the name stays in `custom_data` only. Paddle asks for anything else it needs (such as ZIP). `@paddle/paddle-js` is pinned but loads Paddle's script from `cdn.paddle.com` at run time, so the pin covers the loader only. The payment methods shown follow the Paddle account's own dashboard settings; PayHub sends no method list.
- **AC-6**: A public route `paddle/checkout` (the account's default payment link; Paddle forces one) reads `?_ptxn=`, finds the payment by `payments.paddle_transaction_id` (soft deleted payments included) and redirects to its uuid pay page (`pay.show`, not the short link), or shows the Unavailable page when nothing matches or the payment is soft deleted. It never changes status and answers with the existing `pay-page` limiter. The value the admin form shows for Paddle is built with `url('paddle/checkout')`, so a folder install such as `/payhub` is right. On a live account the domain must be approved by Paddle first.
- **AC-7**: The checkout endpoint `pay/{payment}/paddle/checkout` takes no amount, currency, product or account from the request. It returns 422 unless the payment's provider is Paddle, its status is `pending`, its account exists and is active, a consent record exists, and the payment is not soft deleted or past its own `expires_at`. It creates one Paddle transaction with: top level `currency_code` equal to `Payment.currency` (upper case) and `collection_mode` automatic; one non catalog item (the account's `product_id`, quantity 1) whose price has `description` of the payment's formatted reference code (for example "Payment #000123"), no `name`, `unit_price` equal to `Payment.amount` in the same currency, and `tax_mode` `internal` (tax inclusive, set on the price); no customer or address (the transaction stays `draft`); and `custom_data` keys `payhub_payment_uuid` and `payhub_reference`. It saves `paddle_transaction_id` and returns `{transactionId, clientToken, environment}`. One transaction exists per payment and is reused on every later call. Creation runs under a per payment lock (`Cache::lock`, hold of `lock_seconds`, default 45, which must stay above `timeout` plus `connect_timeout`; 5 second wait; 409 if busy) and re reads the payment inside the lock. A failure after the request was sent counts as unknown: PayHub logs the transaction id from Paddle's reply when there is one, and if the save failed the webhook still finds the payment through `custom_data`. A named limiter `paddle-checkout` allows 10 requests per payment UUID per hour and 30 per IP per hour. A Paddle error (including `transaction_default_checkout_url_not_set`) returns 502 with a fixed message, never Paddle's text, and goes to Sentry.
- **AC-8**: Once `paddle_transaction_id` is set, the payment's amount, currency, account and brand are locked and a change is refused with a plain message; a different amount needs a new payment. Cancel and delete (and expiry past `expires_at`) first cancel the Paddle transaction through the API (`PATCH /transactions/{id}` with status `canceled`) and go ahead only if Paddle accepts. If Paddle refuses because the transaction is already paid or completed, the cancel or delete is refused with a plain "this payment is being confirmed" message; if the call fails or times out, it is refused too (fail closed). A scheduled command `paddle:cancel-expired-transactions` (every 10 minutes, with the other sweeps) cancels the Paddle transaction of an expired `pending` Paddle payment the same way. A success that still arrives for a cancelled or deleted payment follows AC-13.
- **AC-9**: The client sees only PayHub's fixed messages, never Paddle text. A Paddle.js `checkout.completed` event is a hint only: the page switches to the waiting state and never writes status. The payment's status changes only by the webhook (AC-12). A `pending` Paddle payment with a transaction and an active account mounts the frame again on the same transaction when the page is reloaded before `checkout.completed`. If its account was deactivated, it shows the waiting state, never Unavailable, because the client may have just paid.
- **AC-10**: The waiting state polls `pay/{payment}/paddle/status` every 3 seconds while the tab is visible. The endpoint only reads `Payment.status` (no Paddle call) and returns `state` only (`completed`, `waiting` or `unavailable`: `unavailable` means `cancelled`, `failed` or soft deleted; the route binding loads soft deleted payments so this is not a 404), with a 60 per minute throttle. `completed` goes to the Success route. After 10 minutes of waiting a fixed "we are still confirming, do not pay again" message appears.
- **AC-11**: The route `webhook/paddle/{paddleAccount}` is excluded from CSRF, keeps the raw body, and verifies `Paddle-Signature` (`ts=<unix>;h1=<hex>`; HMAC SHA256 of `ts:rawBody` with the account's `webhook_secret`; compared with `hash_equals`; any one of several `h1` values may match) and rejects a timestamp outside `config('services.paddle.webhook_tolerance_seconds')` (default 300). It answers 401 until a `webhook_secret` is saved. A valid delivery runs `HandlePaddleWebhookJob` synchronously (`dispatchSync`) and returns 200 only when it finishes, well inside Paddle's 5 second limit; if the job throws, the route returns 500 so Paddle retries. `SendPaymentNotification` goes out after the commit and after the response.
- **AC-12**: `HandlePaddleWebhookJob` inserts the event's `event_id` into `processed_paddle_events` (unique) inside the same database transaction as the status update, so a failed job leaves no event row and Paddle's retry is processed. It finds the payment by `data.custom_data.payhub_payment_uuid` (including soft deleted payments), with a fallback of `data.id` against `paddle_transaction_id`, and requires that payment to belong to the route's account. On `transaction.completed` it requires the event's `data.details.totals.total` (a string, cast to an integer only inside `PaddleWebhookPayload`) to equal `Payment.amount` and `data.currency_code` to equal `Payment.currency` (case ignored). Only then does it set `completed` and set `paid_at` from the event's `occurred_at` (else now). `completed` is terminal.
- **AC-13**: A mismatch (amount or currency), a payment that belongs to another account than the route's, or a success for a soft deleted or `cancelled` payment leaves the payment unchanged, writes an error log, a Sentry event tagged `payment.provider=paddle` (grouped by reason, never by the unique reference) through `PaddleSentry`, and an attempt row with the reason. An event whose payment cannot be found gets the error log and the Sentry event only (an attempt row needs a payment). The dedupe row is final, so Paddle's retry does not reprocess it (the remedy is the runbook in `## Follow-up`). A soft deleted payment is never restored. The route still returns 200. A webhook for a deactivated account is still processed.
- **AC-14**: `transaction.completed`, `transaction.payment_failed`, `transaction.canceled`, `transaction.paid` and the adjustment events (`adjustment.created`, `adjustment.updated`) each write a row to the shared `payment_attempts` table through a new `PaddleAttemptExtractor` and one line in `config/payment_attempts.php`, keyed by `event_id`, after the status transaction commits. A mismatched success passes `reason` through the logger context so it is not logged as a success. Failed, canceled, paid and adjustment events never change `Payment.status` (a refund is made and read in Paddle's dashboard, out of scope). Every other event type returns 200 after dedupe and is logged at info level only. No secret, key or card value reaches the log or the table.
- **AC-15**: Stalls in the frame go to `pay/{payment}/paddle/event` (`PaddlePageEventRequest`, a fixed event list: `sdk_load_failed`, `init_failed`, `checkout_error`, `checkout_failed` (Paddle's `checkout.payment.failed`), `timed_out` (the frame did not load within `frame_timeout_seconds`); cleaned text, limiter `paddle-event`, never a lock, never a status change) into `paddle_page_events`, with the short browser label from `App\Support\ClientInfo`. Admins see the rows on the payment page as "Frame events". The table never holds card values or the client token.
- **AC-16**: `config/services.php` gets a `paddle` block: `hosts` per environment (`sandbox` `https://sandbox-api.paddle.com`, `live` `https://api.paddle.com`), `csp_hosts` per environment (script, frame, connect), `webhook_tolerance_seconds` (300), `lock_seconds` (45), `frame_timeout_seconds` (30), `connect_timeout` (5), `timeout` (15), `ip_cap_per_hour` (30), `minimums` and `maximums`. Everything is read with `config()`, never `env()`. No `.env` secret is added. The Content Security Policy gets the Paddle hosts (including `https://cdn.paddle.com` for the script) only on a Paddle account's pay page (added to `SecurityHeaders::PAY_PAGE_ROUTES` handling). A staging check (Build plan step 12) confirms or corrects every item under **Open questions** in `## Follow-up` before merge to `master` (the tax inclusive total check outside the US blocks the merge, not only a live key), and any field or event name that differs is fixed in `PaddleClient` or `PaddleWebhookPayload`, the only places that know Paddle field names.

## Decision

**Chosen option**: Option 1: Paddle inline checkout on PayHub's pay page, a server created transaction per payment, and paid status from the signed webhook only.

PayHub creates the transaction with the amount from the `Payment` record and the payment UUID in `custom_data`, once per payment, and mounts Paddle's frame after consent. Only a verified, deduplicated `transaction.completed` with an exact total and currency match completes the payment. There is no scoped lookup exception and no read of Paddle's status at all.

**Implementation skills**: `laravel-best-practices` (`.claude/skills/laravel-best-practices/`) · `inertia-vue-development` (`.claude/skills/inertia-vue-development/`) · `wayfinder-development` (`.claude/skills/wayfinder-development/`) · `pest-testing` (`.claude/skills/pest-testing/`) · `provider-parity-check` (`.claude/skills/provider-parity-check/`) · Paddle plugin skills `paddle:checkout-web`, `paddle:webhooks`, `paddle:sandbox-testing` (installed with the `paddle@claude-community` plugin)

## Rationale

Reasoning and options: see `rationale.md`.

## Feature design

**Data model sketch** (migrations for the account table, the payment columns, processed events and frame events):

- `paddle_accounts`: `id`, `account_name`, `prefix` nullable, `api_key` (encrypted, hidden, not fillable), `webhook_secret` nullable (encrypted, hidden, not fillable), `client_token` (public, safe in page props), `environment` (`sandbox` or `live`), `product_id`, `is_active`, timestamps.
- `payments` new columns: `paddle_account_id` (foreign key, nullable, indexed, `restrictOnDelete`), `paddle_transaction_id` (nullable, unique, `txn_...`, written only by the checkout endpoint).
- `processed_paddle_events`: `id`, `event_id` (unique), `event_type`, timestamps.
- `paddle_page_events`: `id`, `payment_id` (foreign key, cascade), `event` (fixed list), `code` nullable (max 64), `detail` nullable (cleaned, max 255), `client_info` nullable, `created_at`.
- No attempts table: rows go to the shared `payment_attempts` table.

Relationships: `paddle_accounts` 1:N `payments`; `payments` 1:N `payment_attempts`; `payments` 1:N `paddle_page_events`. Agents reach an account through `user_payment_accounts`.

**State transitions**: `pending` to `completed` on a matching verified `transaction.completed`. Paddle never sets `failed` in v1. A failed, canceled, paid or adjustment event, a browser event or a poll leaves the status unchanged. `completed` is terminal.

**API surface**:

| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `paddle-accounts` (resource, no `show`), `activate`, `deactivate`, `test-connection` | GET/POST/PUT/DELETE/PATCH | account fields from AC-1 | rows with `has_api_key`, `has_webhook_secret`, never the secrets | `role:admin` | 403, 404, 422 |
| `pay/{payment}` and `pay/{payment}/{ref}` (new `showPaddle` branch) | GET | payment UUID | Inertia page with brand, policies, amount, currency, client email, country | public (UUID) | 404, redirect to Success when completed, Unavailable when not payable |
| `paddle/checkout` (default payment link) | GET | `_ptxn` query | redirect to the pay page | public, `pay-page` limiter | 404 shown as Unavailable |
| `pay/{payment}/paddle/checkout` | POST | none (UUID in path) | JSON `{transactionId, clientToken, environment}` | public (UUID), limiter `paddle-checkout` | 409 busy, 422 not payable or no consent, 429, 502 (Paddle error) |
| `pay/{payment}/paddle/status` | GET | payment UUID | JSON `{state}` | public (UUID), throttle 60 per minute | 404, 429 |
| `pay/{payment}/paddle/event` | POST | `event`, `code`, `detail` | 204 | public (UUID), limiter `paddle-event` | 422, 429 |
| `webhook/paddle/{paddleAccount}` | POST | raw body and `Paddle-Signature` | 200 after the job | signature, CSRF excluded | 401, 404, 500 (job threw) |

**Value sourcing**:

| Action | Value produced / displayed | Source |
|---|---|---|
| Checkout | Paddle product id | the payment's account `product_id` |
| Checkout | `unit_price` amount and currency | `Payment.amount` cents and `Payment.currency`, upper case (never the request) |
| Checkout | tax mode | fixed `internal` (tax inclusive), decided in this spec |
| Checkout | price `description` | `Payment::formattedReferenceCode()` (for example "Payment #000123") |
| Checkout | `collection_mode` | fixed `automatic` |
| Checkout | `custom_data` keys | `Payment.uuid` and `Payment::formattedReferenceCode()` |
| Checkout | API key and host | the payment's `paddle_accounts` row, key decrypted server side, host from `config('services.paddle.hosts.{environment}')` |
| Checkout | consent check | the existing `payment_consents` record |
| Checkout | client token and environment | the account's `client_token` and `environment` |
| Pay page | prefilled email and country | `Payment.client_email`, `Payment.country` (country only when a valid two letter code); the name is not prefilled (Paddle.js cannot) |
| Pay page | whether to mount the frame or show waiting | `Payment.status`, the account's `is_active`, and the browser's `checkout.completed` hint |
| Pay page | frame hosts for the CSP | `config('services.paddle.csp_hosts.{environment}')` |
| Default link | which payment | `payments.paddle_transaction_id` equal to `_ptxn` |
| Test connection | product facts | `GET /products/{id}` |
| Form validation | minimum and maximum amount | `config('services.paddle.minimums')` and `maximums` by currency |
| Status | state shown | `Payment.status` only |
| Webhook | account and secret | route `{paddleAccount}` row, `webhook_secret` decrypted |
| Webhook | which payment | `data.custom_data.payhub_payment_uuid`, fallback `data.id` against `paddle_transaction_id`, checked against the route's account |
| Webhook | amount and currency checked | event `data.details.totals.total` (cast to int in `PaddleWebhookPayload`) and `data.currency_code` against `Payment` |
| Webhook | idempotency key | the envelope's `event_id` |
| Webhook | `paid_at` | the envelope's `occurred_at`, else `now()` |
| Webhook | timestamp window | `config('services.paddle.webhook_tolerance_seconds')` |
| Cancel, delete and expiry | whether allowed | Paddle's answer to `PATCH /transactions/{id}` status `canceled` (refused when paid or completed, fail closed on error) |
| Frame events | frame timeout | `config('services.paddle.frame_timeout_seconds')` |
| Frame events | browser label | `App\Support\ClientInfo` |

**Key invariants**:
- Only a verified, deduplicated `transaction.completed` with matching account, total and currency ever sets `completed`. The browser, `checkout.completed`, the checkout reply and the poll never do.
- A transaction never uses an amount, currency, product or account from the request, and discounts cannot be added in the frame.
- Each payment has at most one Paddle transaction, and once it exists its amount, currency, account and brand never change.
- `completed` is terminal. The API key and webhook secret are never logged, stored in a URL or returned; the client token is public and is never stored in a table other than the account.
- Amounts are integer minor units everywhere (Paddle takes them as strings, converted only inside `PaddleClient`). Any Paddle value PayHub does not recognize is logged and ignored, and never fails a payment update.

**Security model**:
- Account management is `role:admin` only. Pay, checkout, status and event routes are public but scoped by the unguessable payment UUID. The webhook is protected by the signature and the timestamp window. The default payment link only redirects.
- **Compliance scope is PCI DSS.** Paddle's frame collects the card, so the target is SAQ A (to confirm with Paddle or an assessor).
- Paddle is the legal seller and appears on the client's card statement and receipts; it pays out net of tax and fees and runs refunds and chargebacks. This is a business risk the engineer accepted, not a code risk.
- Paddle's Acceptable Use Policy may refuse an agency taking payments for other brands. The build and sandbox testing do not depend on that answer; a live key does (see `## Follow-up`). No code guard was chosen.
- Checkout abuse is limited by the limiter, the lock and the one transaction rule. Raw Paddle text goes to logs for operators only; clients see fixed strings (AC-9).
- A cancel or delete cancels the Paddle transaction first, so a paid transaction blocks it. Money taken while the payment stays `pending` is now only a mismatch or a rare race; it raises a Sentry event and the remedy is a refund in Paddle's dashboard.

**Configuration required**:
- `config/services.php` `paddle` block (AC-16). No new `.env` variable: the API key and webhook secret live encrypted per account.
- Composer package `paddlehq/paddle-php-sdk`, wrapped by `PaddleClient`. npm package `@paddle/paddle-js`, pinned, used only in `resources/js/lib/paddleEmbed.ts`.
- In Paddle, per account: one product (any tax category Paddle accepts for the use; confirm in AC-16), an API key that can read products and write transactions, a client side token, a default payment link set to `https://<domain>/paddle/checkout` (on live the domain must be approved), and a notification destination pointing at `webhook/paddle/{id}` with `transaction.completed`, `transaction.paid`, `transaction.payment_failed`, `transaction.canceled`, `adjustment.created` and `adjustment.updated`, whose secret is pasted into PayHub.
- `public/build` is committed, so rebuild with `npm run build` after the page changes.

**Critical test scenarios**:
- Happy path: create a USD and a GBP payment, pay with `4242 4242 4242 4242` in the sandbox frame, the signed `transaction.completed` completes it with the exact total, verifies **AC-5**, **AC-7**, **AC-11**, **AC-12**.
- Failure case: a `transaction.completed` whose total or currency differs stays `pending` with a Sentry event and an attempt row, verifies **AC-12**, **AC-13**.
- Failure case: a repeated `event_id` changes nothing, and a failed job leaves no event row, verifies **AC-11**, **AC-12**.
- Failure case: the job throws, the route returns 500 and leaves no event row; the retry then completes the payment, verifies **AC-11**.
- Failure case: a success for a soft deleted or cancelled payment is not completed and raises an error log, a Sentry event and an attempt row, verifies **AC-13**.
- Failure case: the decline card `4000 0000 0000 0002` writes a failed attempt row and leaves `pending`, verifies **AC-14**.
- Failure case: no default payment link in Paddle, the checkout endpoint returns 502 with a fixed message and a Sentry event, verifies **AC-7**.
- Edge: a second checkout call returns the same transaction id; concurrent calls create one transaction, verifies **AC-7**.
- Edge: edits to amount, currency, account or brand are refused once a transaction exists, verifies **AC-8**.
- Edge: cancel and delete cancel the Paddle transaction first; a paid or completed transaction, or a failed API call, refuses them; the expiry command cancels an expired `pending` payment's transaction, verifies **AC-8**.
- Edge: reload before `checkout.completed` mounts the frame on the same transaction; the status poll for a soft deleted payment returns `unavailable`, not 404, verifies **AC-9**, **AC-10**.
- Failure case: a webhook for a payment of another account, or an unknown payment, changes nothing and raises Sentry, verifies **AC-13**.
- Edge: `paddle/checkout?_ptxn=` redirects to the right pay page, and an unknown id shows Unavailable, verifies **AC-6**.
- Auth/permission: a non admin cannot reach `paddle-accounts`; a bad signature or stale timestamp gets 401; checkout without consent gets 422, verifies **AC-1**, **AC-7**, **AC-11**.

## Build plan

Order follows the Tracer Bullet approach (no build approach is recorded in `AGENTS.md` or a scope header, so this is a noted default): a thin end to end thread to the sandbox first, then thicken.

1. **Step 0, SDK check**: require `paddlehq/paddle-php-sdk` and confirm it works on PHP 8.3 with the project's Guzzle, can create a transaction with a non catalog item and `tax_mode` internal, read a product, and verify a webhook signature. If not, wrap Laravel's `Http` client behind the same `PaddleClient`. Satisfies **AC-2**, **AC-7**, **AC-11**.
2. Migrations, `PaddleAccount` model and factory, `ProcessedPaddleEvent`, `PaddlePageEvent`, the `PaymentProvider::Paddle` case, the `config/services.php` block and the `config/payment_attempts.php` line. Satisfies **AC-1**, **AC-4**, **AC-16**.
3. Admin account CRUD (delete refused while payments exist), request classes, `activate`, `deactivate`, `test-connection`, and the Vue admin pages. Satisfies **AC-1**, **AC-2**.
4. `PaddleClient` (the only SDK user), checkout endpoint, lock, limiter, `showPaddle` pay page, `paddleEmbed.ts` and the CSP hosts, run once against the sandbox. Satisfies **AC-5**, **AC-7**, **AC-16**.
5. The default payment link route. Satisfies **AC-6**.
6. Webhook route, signature check, `PaddleWebhookPayload`, `HandlePaddleWebhookJob` dispatched synchronously, dedupe, completion with a lookup that includes soft deleted payments, `paid_at`, and the notification after the commit. Satisfies **AC-11**, **AC-12**.
7. Waiting state, status poll, `checkout.completed` hint, and the Success and Failed pages. Satisfies **AC-9**, **AC-10**.
8. `PaddleAttemptExtractor`, `PaddleSentry`, and the mismatch, failed and canceled rows. Satisfies **AC-13**, **AC-14**.
9. Frame events endpoint, request class, limiter, table and the admin "Frame events" panel. Satisfies **AC-15**.
10. Edit lock, cancel and delete through `PaddleClient::cancelTransaction` (fail closed), and the `paddle:cancel-expired-transactions` command in `routes/console.php`. Satisfies **AC-8**.
11. Currency, limits and `client_email` rules in the request classes, clearing `paddle_*` columns on a provider change, then the parity sweep (forms, assignment, CSV, search, dashboard, badge, sidebar, `CentralSummary`, admin lock notice) with `provider-parity-check`. Satisfies **AC-3**, **AC-4**.
12. Pest tests for every scenario above, then the staging check: answer the Open questions, fix names in `PaddleClient` and `PaddleWebhookPayload`. Satisfies **AC-16** and verifies all.

## Consequences

**Positive**:
- Reuses the signed webhook only rule with no scoped exception and no lookup code, the same as Whop and Dodo.
- Inline checkout keeps PayHub's brand page and needs no redirect.
- The client always pays PayHub's exact amount (tax inclusive), and a mismatch can never complete a payment.

**Negative / tradeoffs**:
- Paddle's rules may refuse this use. Everything here can be built and tested in the sandbox, but a live key may never be approved, so the work could end up unused.
- Paddle is the seller of record: its name is on statements and receipts, refunds and chargebacks run through Paddle, and PayHub has no refund feature for it.
- The payout is lower than the payment by Paddle's fee (5 percent plus 50 cents per checkout at the time of research), so PayHub totals will not match deposits.
- A missed webhook leaves a paid payment `pending` until Paddle retries (about 60 times over 2 days on live) or an admin replays it; there is no lookup fallback by design.
- Paddle has no idempotency header that we found, so double click safety rests on PayHub's lock and the one transaction rule.
- Paddle's frame is a third party script and frame on the pay page, so the CSP hosts must be kept right, and there is no Apple Pay (the domain's Apple Pay file belongs to Square).
- A payment with a transaction can never change amount, currency, account or brand, and cancel, delete and expiry depend on Paddle's API answering; if Paddle is down they are refused, and a paid transaction blocks them.
- A new dependency (`paddlehq/paddle-php-sdk`) and a new npm package on the money path.

**Neutral**:
- The provider count becomes thirteen, so `AGENTS.md` wording ("twelve providers"), the parity skill and the parity reviewer agent need updating after the build.
- Redirect, a read only resolver, refund handling and PKR are deliberately left out and can be added later by a new spec.

## Follow-up

**Before a live key**:
- [ ] Ask Paddle support in writing, and get the answer in writing: can an agency collect payments from clients of several brands under one account, is design, marketing or consulting work allowed when sold through Paddle, and does a payment link on a PayHub domain (including a sub folder install) pass domain approval? The questions are in `docs/research/paddle.md`. No live API key goes into PayHub before this.

**Open questions** (answered by the staging check, AC-16; none tested yet because no webhook has been received):
- [ ] The `transaction.completed` payload: exact field names for the transaction id, `details.totals.total`, `currency_code`, `custom_data` and `occurred_at`, and that `custom_data` is copied from the transaction.
- [ ] Does `details.totals.total` equal the sent amount for a card payer outside the US with a tax inclusive price? If not, which total field does the check use. This one blocks the merge: if the total differs for EU or UK payers, every such payment would stay `pending`.
- [ ] Does `PATCH /transactions/{id}` with status `canceled` work on a `draft` or `ready` transaction, and what error does Paddle return once it is paid or completed? If cancel does not work on drafts, AC-8 needs a different rule (a new spec).
- [ ] Does the frame mount again on a reload for a transaction that has had no payment attempt, and for one that had a declined attempt?
- [ ] Do Paddle's retried and replayed webhooks carry a fresh `Paddle-Signature` timestamp? If not, the 300 second window rejects every retry and `webhook_tolerance_seconds` must widen.
- [ ] After a declined card, can the client retry on the same transaction? If not, a replacement rule (like Dodo's) must be added by a new spec; v1 never replaces a transaction.
- [ ] The frame, script and connect hosts Paddle.js needs for `csp_hosts` on sandbox and live, read from the browser console, and which wallets show.
- [ ] The event names and codes Paddle.js emits (`checkout.completed`, `checkout.error`, `checkout.failed` and the others) and whether the frame mounts reliably with `frameTarget`.
- [ ] A GBP payment end to end with a test card (only GBP transaction creation was tested), and the real minimum payment on live per currency (sandbox said 70 cents and 55 pence).
- [ ] Does `paddlehq/paddle-php-sdk` support the calls in AC-2, AC-7 and AC-11, or must `PaddleClient` use `Http`?
- [ ] Is there an idempotency header on `POST /transactions`? If yes, use the payment UUID as the key.
- [ ] Which SAQ type applies to Paddle's frame, and what appears on the client's card statement.

**Tools**:
- [ ] The `paddle@claude-community` plugin (sandbox, live and docs MCP servers, plus agent skills) is already installed; the live server can act on a real account. Add the sandbox and docs servers to `AGENTS.md` as recommended once built, and keep the live server disconnected for normal work.

**Runbook**:
- [ ] Write a short runbook in `docs/`: (1) a paid payment still `pending`: replay the notification from Paddle's dashboard (the dedupe makes a replay safe); (2) money taken but the payment left `pending` (mismatch, or success after cancel or delete): find the Paddle transaction from the Sentry event, refund it in Paddle's dashboard, create a new payment link. Add a Sentry alert rule on `payment.provider=paddle` events.

**Docs**:
- [ ] After the build, `/sync` should update `AGENTS.md` (thirteen providers, a Paddle paragraph, the "all twelve" rule), `docs/agent.md`, the `provider-parity-check` skill and the `provider-parity-reviewer` agent.
- [ ] Add `docs/research/paddle.md` findings that changed (tax inclusive works, GBP draft works, minimums) so the research file matches this spec.
