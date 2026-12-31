# 0024. Ziina payment provider

**Date**: 2026-12-31
**Status**: In Progress

## Summary

Ziina becomes the fourteenth provider. The client pays on Ziina's own page (a redirect) in USD or GBP. PayHub never trusts a browser or webhook message alone: it asks Ziina for the payment status (a lookup) before marking anything paid. Every Ziina link is saved, so a late payment on an old link is still matched.

## Requirements

**User stories**:
- As an admin, I want to add a Ziina account so that staff can take payments with it.
- As a client, I want to pay on Ziina's page and come back to a clear result.
- As staff, I want a payment marked paid only when Ziina confirms it.

**Acceptance criteria**:
- **AC-1**: An admin can create, edit, activate and deactivate a Ziina account (name, prefix, API key, test mode switch). The key is encrypted, never shown again and not mass assignable. It cannot be changed while the account has a link that is not closed or is under 72 hours old. Non admins get 403.
- **AC-2**: A payment can use a Ziina account only in USD or GBP. Any other currency is rejected with `This Ziina account only accepts USD and GBP payments.`
- **AC-3**: Pay now (after consent) creates a Ziina payment intent from the amount and currency on the PayHub record, with tips off, expiry 1 hour ahead and message `{brand name} #000123`, then sends the client to Ziina's page.
- **AC-4**: While the latest link is still payable, Pay now reuses it. Two clicks at once create one intent. A new one is made only after the old one is closed: Ziina reports it `canceled`, or it is still `failed` when asked after it expired (until then a `failed` link counts as payable). If PayHub cannot tell, it creates nothing and shows a fixed retry message.
- **AC-5**: A payment becomes `completed` only when a lookup of one of its saved intents returns `completed` with the same amount and currency. The notification is sent once.
- **AC-6**: A completed intent with a different amount or currency leaves the payment `pending`, goes to Sentry and shows in the admin attempt log.
- **AC-7**: The webhook is accepted only with a valid `X-Hmac-Signature` for that account's secret. It only triggers a lookup. A repeated message changes nothing.
- **AC-8**: If no webhook arrives, the pay page status poll or a sweep every 10 minutes still settles the payment.
- **AC-9**: A failed or cancelled try leaves the payment `pending`, writes an attempt row, and the client can try again.
- **AC-10**: While any saved intent is not closed (see Behaviour rules), the payment's amount, currency, account and brand cannot change and it cannot be deleted.
- **AC-11**: Each intent records whether it was a test. A payment completed by a test intent shows a test badge to staff and counts in PayHub like other sandbox payments, but is never sent to the sales portal. A test intent never completes a payment once its account is switched to real mode.
- **AC-12**: `php artisan ziina:register-webhook` warns that it replaces the account's only webhook address, asks to confirm, and saves a new secret only if Ziina accepts it.
- **AC-13**: Ziina appears everywhere the other providers do: pay, success, failed and unavailable pages, payment forms, admin payment page, filters, badge, dashboard, CSV export, user account slots, central dashboard attempts.

- **AC-14**: A completed intent never completes a payment that is deleted, cancelled or moved to another provider or account. It raises an alert instead.
- **AC-15**: A USD amount under 0.55 is rejected when the payment is saved.

**Out of scope**: embedded checkout, AED and PKR, refunds, transfers, Ziina invoices, tips.

## Decision

**Chosen option**: Option 2: redirect with webhook plus lookup, and one saved row per link.

PayHub adds Ziina as a redirect provider whose status is written by one class, `ZiinaChargeResolver`, after a read only lookup (a scoped exception to the webhooks only rule, like Kurv and NMI).

**Implementation skills**: `provider-parity-check` (project skill, `.claude/skills/provider-parity-check/`)

## Rationale

Reasoning and options: see [rationale.md](rationale.md).

## Feature design

**Data model sketch**:

`ziina_accounts` (new)

| Field | Type | Notes |
|---|---|---|
| id | key | |
| account_name | string | required |
| prefix | string | nullable |
| api_key | text, encrypted | required, hidden |
| webhook_secret | text, encrypted | nullable, hidden |
| is_test_mode | boolean | default true |
| is_active | boolean | default true |
| timestamps | | |

`payments` (changed): `ziina_account_id` nullable foreign key; `ziina_intent_id` nullable (the intent that paid, set in the completing update); `ziina` added to the `provider` enum.

`ziina_intents` (new, many per payment)

| Field | Type | Notes |
|---|---|---|
| id | key | |
| payment_id | foreign key | indexed |
| ziina_account_id | foreign key | |
| intent_id | string | unique |
| redirect_url | text | |
| amount, currency | integer, string(3) | what was asked for |
| expires_at | timestamp | UTC |
| is_test | boolean | the value sent as `test` |
| last_status | string | Ziina's status from create or the latest lookup |
| checked_at | timestamp | nullable, last lookup |
| resolution | string | nullable: `paid`, `mismatch`, `duplicate`, `test_ignored`, `not_payable` |
| ziina_account_ref | string | Ziina's `account_id` from the create reply |
| timestamps | | |

No processed events table: the completing write is a guarded update (only from `pending`), so a repeat does nothing.

**State transitions**:
- Payment: `pending` to `completed` only. This provider never sets `failed`.
- Intent `last_status`: `requires_payment_instrument`, `requires_user_action`, `pending` (all live), then `completed`, `failed` or `canceled`. PayHub adds `expired_failed`: a lookup made at least `services.ziina.failed_close_minutes` (5) after `expires_at` still said `failed`. A failed lookup never sets it.

**API surface**:

| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `pay/{payment}/ziina/checkout` | POST | consent (req) | `{url}` | payment uuid, `ziina-checkout` limiter | 409 not payable or unclear, 422 no consent, 502 Ziina error |
| `pay/{payment}/ziina/status` | GET | none | `{state}`: `completed`, `retry`, `waiting`, `unavailable` | payment uuid, `ziina-status` limiter | 404 |
| `webhook/ziina/{ziinaAccount}` | POST | raw body, `X-Hmac-Signature` | 200 | signature, CSRF excluded | 401 bad or missing signature or no secret |
| `admin/ziina-accounts` | resource plus activate, deactivate | name, prefix, api_key, is_test_mode | pages | admin | 403, 422 |
| `ziina:register-webhook {account?} --url=` | CLI | account, https base url, `--force` | result text | server access | Ziina refuses, nothing saved |

Calls to Ziina (host from `config('services.ziina.host')`, `https://api-v2.ziina.com/api`, timeout 15 seconds): `POST /payment_intent`, `GET /payment_intent/{id}`, `POST /webhook`. `App\Services\Ziina\ZiinaClient` is the only class that knows Ziina field names. It has no transfer or refund method.

**Value sourcing**:

| Action | Value | Source |
|---|---|---|
| Create intent | amount, currency_code | `payments.amount`, `payments.currency` (upper case) |
| Create intent | test | `ziina_accounts.is_test_mode` |
| Create intent | expiry | now plus `services.ziina.link_minutes` (60), in Unix milliseconds |
| Create intent | allow_tips | always false |
| Create intent | message | payment's brand name plus `#` and the reference code padded to 6 digits |
| Create intent | success_url, cancel_url, failure_url | the pay page route for the uuid with `ziina_return=success|cancel|failure` (display hint only) |
| Create intent | link | reply `redirect_url` |
| Resolve | paid amount, currency | lookup `amount`, `currency_code` (never `settled`) |
| Resolve | test or real | `ziina_intents.is_test` (Ziina does not return it) |
| Resolve | paid time | time PayHub confirms it (the lookup gives no paid time) |
| Webhook | which payment | body `data.id` matched to `ziina_intents.intent_id` for the route's account |
| Attempt row | error code and reason | lookup `latest_error` when present, else the status |
| Status poll | state | derived from `payments.status`, latest intent `last_status` and `expires_at`, account `is_active` (table below) |
| Test badge, provider reference, search, CSV | intent id and test flag | `payments.ziina_intent_id`, else the latest intent |
| Portal delivery | skip test payments | `ziina_intents.is_test` of `payments.ziina_intent_id` |
| Register command | webhook url and secret | `--url` plus the webhook route for the account; secret is `Str::random(64)` |

**Behaviour rules**:
- **Closed intent**: Ziina reports `canceled`, `last_status` is `expired_failed`, or `resolution` is `test_ignored`, `duplicate` or `not_payable`. A `failed` link that has not expired is not closed.
- **Locks**: `ziina:checkout:{payment}` for checkout, edit and delete; `ziina:resolve:{payment}` inside the resolver. Always taken in that order. Edit and delete refresh the payment inside the lock. A trigger that finds the resolve lock busy sets a recheck flag, as Kurv does.
- **Checkout**: look up the latest intent first. `completed`: run the resolver, create nothing. `pending`: refuse as in progress. `canceled`: create a new one. `failed` or another live status: reuse the link if `is_test` equals the account's mode and at least 5 minutes remain, else refuse until it is `canceled`. Lookup error: refuse. An inactive account refuses checkout but lookups continue.
- **Resolver**: uses the intent's own account and loads the payment with trashed rows. A deleted or cancelled payment, or one moved to another provider or account: `not_payable`, attempt row, Sentry. Amount or currency differs: `mismatch`, one Sentry alert when first set, no more sweeping; the client sees "We are checking your payment" and staff settle it by hand in Ziina. A second completed intent on a completed payment: `duplicate`, Sentry warning (possible double charge). A test intent on a real mode account: `test_ignored`, attempt row, Sentry warning.
- **What gets looked up**: every intent without a `resolution` that is not `canceled` (so `failed` and `expired_failed` ones too). The webhook always looks up the intent it names, whatever its stored status.
- **Sweep**: those intents, for up to 72 hours after they were created. An unclosed intent older than that is still looked up once a day. An `expired_failed` intent is not, and does not hold the API key after 72 hours.
- **Poll**: every 3 seconds for 2 minutes, lookups at most once every 5 seconds per payment. State: `completed` when the payment is completed; `unavailable` for an inactive account or a deleted or cancelled payment; `retry` when the latest intent is `canceled` or `expired_failed`, or `failed` and still reusable; else `waiting`. With `ziina_return=failure` or `cancel` the page shows "Your payment did not go through. You can try again."
- **Webhook**: the lookup runs after the response is sent (production has a sync queue). An unknown intent id, or one belonging to another account: 200 and a log line.
- **Minimum**: `services.ziina.minimums` (`usd` 55, `gbp` 50; the GBP value is unconfirmed), enforced in the store and update requests like the Dodo and Paddle limits.
- **Currency message**: add `ziina` to the PKR rejection list in both payment requests so AC-2's message shows.
- **API key change**: see AC-1. A new key clears `webhook_secret`, so the webhook must be registered again.
- **Account delete**: refused when payments or intents use the account.
- **Messages and logs**: client messages are fixed text. Ziina's error `code` is kept for staff. The key and full replies are never logged.
- **Attempt log**: `PaymentAttemptLogger` with a `ZiinaAttemptExtractor` (field allow list), keyed on intent id, status and error code. `completed` is `succeeded`; `failed` is `failed`; `canceled` before `expires_at` is `cancelled`, after it `failed` with reason "Link expired"; `mismatch`, `duplicate`, `test_ignored` and `not_payable` are `failed` with that reason. Logging a card decline is unproven until staging shows one.

**Key invariants**:
- Amount and currency always come from the server record.
- Only `ZiinaChargeResolver` writes a Ziina payment's status.
- One checkout per payment at a time (lock).
- `intent_id` is unique.

**Security model**:
Admins manage accounts. Agents use a Ziina account only through their assigned account slots, as with other providers. Pay endpoints are public, scoped by the payment uuid and rate limited. The API key can send money out of the Ziina account (it carries every scope), so it is encrypted, hidden, never sent to the browser or logs, and the client class cannot call transfers. Card details are typed on Ziina's page only (PCI, the card security standard: SAQ A, the shortest self check, is likely but unconfirmed). No CSP change.

**Configuration required**:
- No new env vars. The key lives on the account record. `ZIINA_API_KEY` in your local `.env` was only for trial calls and the app never reads it.
- A Ziina account and key per live site that uses Ziina (today: one site).

**Critical test scenarios**:
- Create, redirect, lookup says completed, payment completed once with one notification, verifies **AC-3**, **AC-5**
- Two Pay now clicks make one intent; lookup timeout makes none, verifies **AC-4**
- Amount mismatch stays pending, verifies **AC-6**
- Bad signature gets 401; repeated webhook changes nothing, verifies **AC-7**
- No webhook, sweep completes it, including an older replaced link, verifies **AC-8**
- Edit and delete refused while a link is live, verifies **AC-10**
- Test link after switching to real mode does not complete; a test payment is not sent to the portal, verifies **AC-11**
- Late payment on a deleted payment or an old `failed` link, verifies **AC-8**, **AC-14**
- USD 0.54 is rejected on save, verifies **AC-15**
- Non admin account pages get 403; an agent without the slot gets a validation error, verifies **AC-1**

## Build plan

Built as a thin thread first (no build approach is recorded, so this is assumed), then widened.

1. Migrations, `ZiinaAccount`, `ZiinaIntent`, factories, `PaymentProvider::Ziina`, `services.ziina`, satisfies **AC-1**, **AC-3**
2. `ZiinaClient`, checkout endpoint with lock and consent, `PayZiina.vue`, limiter, `SecurityHeaders::PAY_PAGE_ROUTES`, satisfies **AC-3**, **AC-4**
3. `ZiinaChargeResolver`, status poll, return page handling, satisfies **AC-4**, **AC-5**, **AC-6**, **AC-9**
4. Admin account pages and requests, currency rule in `CurrencySupportResolver` and payment requests, satisfies **AC-1**, **AC-2**
5. Signed webhook, CSRF exclusion, register command, satisfies **AC-7**, **AC-12**
6. Sweep in `routes/console.php`, attempt extractor, Sentry helper, satisfies **AC-6**, **AC-8**, **AC-9**
7. Edit and delete locks, minimum amounts, test badge, portal skip in `PortalCompletedDelivery`, satisfies **AC-10**, **AC-11**, **AC-14**, **AC-15**
8. Parity pass over every surface, using `provider-parity-check` (grep the Kurv and Paddle paths), satisfies **AC-13**
9. Pest tests for the scenarios above, `npm run build`, `docs/agent.md` note, satisfies **AC-1** to **AC-15**

## Consequences

**Positive**:
- A lost or faked webhook cannot mark a payment wrongly.
- No SDK, no new env vars, no CSP change.

**Negative / tradeoffs**:
- Staff cannot edit a payment for up to about an hour plus one sweep after Pay now.
- Ziina has no cancel call, so a link already shared stays payable until it expires.
- One webhook address per account: a second site sharing the key would rely on polling and the sweep.
- Money settles in AED, at about 4.1% plus 1 AED for USD and GBP.
- A test mode account on a live site lets a test card complete a payment in PayHub. The badge and a warning on the account page and payment form are the only guards; the sales portal is not told.
- After a failed card the client may wait up to an hour for a fresh link.

**Neutral**:
- Thirteen becomes fourteen in `AGENTS.md` and the parity skill and agent.

## Follow-up

- [ ] On staging: register the webhook, save a real body and signature, and confirm the field names (`data.id`, `event`) and the create webhook reply.
- [ ] On staging: find out whether a `failed` intent can still be paid on Ziina's page. This is a gate before live. If it cannot, AC-4 may make a new link right after `failed`.
- [ ] No decline card is known (`4000 0000 0000 0002` succeeds). Ask Ziina.
- [ ] Ask Ziina about using one account for several brands (terms clause 20.2(vi)) before going live.
- [ ] Ask Ziina for a key that cannot make transfers.
- [ ] Add the Ziina Docs MCP (`https://docs.ziina.com/mcp`, docs only) and list it under `AGENTS.md` Agent skills.
