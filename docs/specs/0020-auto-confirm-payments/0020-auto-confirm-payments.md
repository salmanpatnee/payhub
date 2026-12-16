# 0020. Auto confirm payments in the sales portal from the payment utility

**Date**: 2026-12-15
**Status**: In Progress

## Summary

When a customer pays and the payment utility (the "payhub", a Laravel app deployed once per merchant) marks the payment Completed, it will tell the sales portal. The portal then confirms the matching payment row by itself, so an accountant no longer has to click Confirmed for these payments. The portal side is one small new controller and a config file with no database change, because another party maintains the portal. The utility side does the careful work: it keeps retrying until the portal has answered.

## Context

> ⚠️ Premise note: you chose not to keep a trace of auto confirmed payments (no table, no log line for confirmations). A payment confirmed by mistake therefore cannot be told apart on the portal from one an accountant confirmed by hand, apart from the utility's own delivery columns. To limit the blind spot, the portal writes one `error_log` line for every refused message (409), which needs no schema change. Consider logging confirmations too (see Follow-up).

The sales portal (CodeIgniter 3) records every customer payment as a row in `accounts`. A new row starts as Pending (`PayConfirm = 0`). An accountant opens Payment Confirmation and presses Confirmed, which sets `PayConfirm = 2` and emails the salesperson. This is manual and slow.

Customers pay through the payment utility. Several deployments of the same Laravel codebase exist, each with its own merchant and providers (Stripe, Square, Revolut, Authorize.net and others). The utility already knows the truth: a provider webhook moves a payment from `pending` to `completed`. The utility links to the portal only by text: the salesperson pastes the payment link (`https://<host>/pay/<uuid>/<REF>`, or the newer short form `/p/<short_code>/<REF>`) into `accounts.InvoiceDetails`. Only about a third of portal payments carry such a link; the rest are bank transfers or empty and stay manual.

Constraints that shape this design:
- The portal is maintained by another party, so its change must be small, easy to review, and free of schema changes.
- A payment reference number is unique only inside one deployment (`ADST-001134` and `PRISM-001134` both exist). The payment `uuid` is unique everywhere.
- Production utility deployments run the queue in `sync` mode, so no queue worker exists. A scheduler (cron running `schedule:run`) is available.
- The utility has no refund or dispute status, so a Completed payment may still be refunded later without the utility knowing.
- The portal data already has two ambiguous cases: `ADST-001153` appears on orders 19 and 20 (both 164 USD) and `ADST-001072` appears twice on order 6 (600 GBP and 560 USD).
- This touches payment confirmation (money). No card data moves, only status and amount.

## Requirements

**User stories**:
- As an accountant, I want payments that the utility has completed to be confirmed automatically so that I only handle exceptions.
- As a salesperson, I want the same confirmation email as today so that I know the payment is confirmed.
- As the maintainer of the portal, I want a small, self contained change so that I can review and deploy it safely.
- As the owner of the utility, I want undelivered notifications to be retried so that no completed payment is missed.

**Acceptance criteria** (the contract, each is independently checkable):
- **AC-1**: A correctly signed "completed" message whose `uuid` appears in the `InvoiceDetails` of exactly one money matching `accounts` row with `PayConfirm = 0` (Pending) sets that row to `PayConfirm = 2` and `DateUpdated` to today, and the endpoint answers 200 with result `confirmed`.
- **AC-2**: A message that also carries a `short_code` is matched on either key: the `uuid`, or the text `/p/<short_code>/<reference>`. The rows found by the two keys are joined and de duplicated by row `Id`, then handled exactly as in AC-1.
- **AC-3**: "Money matching" means the row's `PaidAmount` (portal text, in currency units) equals the message `amount` (cents) divided by 100, and the row's currency code (from `CurrencyId` through the config map) equals the message `currency`, ignoring case. A `PaidAmount` that is not a number after removing commas and spaces, or a `CurrencyId` missing from the map, means the row does not money match.
- **AC-4**: A repeated delivery of an already confirmed payment (the only money matching row already has `PayConfirm = 2`) answers 200 with result `already_confirmed`, changes nothing, and sends no second email.
- **AC-5**: A request with a missing or wrong signature, an unknown source, a timestamp more than 5 minutes away from server time, or a method other than POST is rejected (401 or 405, with the same short body for every 401) and changes nothing. The signature is checked before any database query.
- **AC-6**: If no row contains a key, the endpoint answers 404 `not_found` (the utility retries later). If rows contain a key but none money matches, it answers 409 `amount_mismatch`. If more than one row money matches, 409 `ambiguous`. If the only money match has `PayConfirm` 1 or 3 (a person decided), 409 `rejected`. Rows whose `accounts.Status` is not 1, or that have a record in the `refund` table, are ignored as candidates. A 409 changes nothing, writes one `error_log` line on the portal, and the payment stays on the manual list.
- **AC-7**: After a successful confirmation, the portal sends the same email to the salesperson as the Confirmed button. A failed email does not undo the confirmation or change the response.
- **AC-8**: On the utility, a payment with `status = completed` and `paid_at` on or after `PORTAL_WEBHOOK_START` is delivered within about 2 minutes, and each payment is marked delivered once the portal answers 200 or 409.
- **AC-9**: On the utility, only a JSON reply with a known result counts as an answer (200 `confirmed` or `already_confirmed`, 409). Anything else (404, 401, 400, 405, 413, 5xx, a timeout, a redirect, an HTML page) is retried: the delay doubles from 1 minute up to 60 minutes, and delivery is given up 48 hours after `paid_at` (or `updated_at` when `paid_at` is null). The last error is kept in `portal_last_error`, and the first 401 for a payment is logged as a warning so a wrong secret is noticed.
- **AC-10**: On the utility, a deployment with an empty `PORTAL_WEBHOOK_URL`, `PORTAL_WEBHOOK_SECRET` or `PORTAL_WEBHOOK_SOURCE` sends nothing, a URL that is not `https://` is refused, and deployments work independently.
- **AC-11**: For the known data cases: `ADST-001153` (two identical 164 USD rows) is never auto confirmed (409 `ambiguous`); `ADST-001072` is confirmed only for the row that matches the utility's amount and currency.

## Options considered

### Option 1: Utility pushes a signed message to a small portal endpoint, with a retrying scheduled sender

When a payment completes, a scheduled command on the utility finds completed payments not yet delivered and posts a signed JSON message to one portal endpoint. The portal matches by uuid, checks the money, and updates one row.

**Pros**:
- Portal change is one controller and one config file, with no schema change.
- No edits to the 13 code paths that set Completed on the utility.
- Retries and "do not lose it" live in one codebase the owner controls.

**Cons**:
- Confirmation can be up to about 2 minutes late.
- The portal exposes a public endpoint, so the signature check must be correct.

### Option 2: Portal pulls completed payments from every utility on a schedule

The portal runs a job that calls each deployment's API and matches the results.

**Pros**:
- Nothing public on the portal side.
- Cannot lose events, because the portal can always ask again.

**Cons**:
- Needs a scheduled job, a list of deployments with tokens, and cursors on the portal, which is more for the other party to maintain.
- Needs a new read API on every deployment.

### Option 3: Utility writes directly into the portal database

**Pros**:
- Fastest to build.

**Cons**:
- Ties two applications to one schema and skips the portal's rules and email. Not recommended.

## Decision

**Chosen option**: Option 1: push from the utility to a small portal endpoint.

The utility delivers a signed "payment completed" message from a scheduled sender with retries, and the portal confirms a row only when exactly one row matches the key, the amount and the currency.

## Rationale

The constraint that matters most is that the portal is owned by someone else: a single controller with no schema change is the smallest thing they can review. The utility already needs retries to survive downtime, and there it is one shared codebase, so the work is written once and enabled per deployment with two env values. Reading completed payments from the database every minute avoids changing the 13 completion paths and cannot miss a payment, even if a webhook job fails.

The engineer first chose one shared signing secret, then accepted the cross check recommendation of one secret per deployment. The reason: the payment uuid is in the link every customer receives and the amount is on the pay page, so a leaked secret would let anyone confirm an unpaid link. With a secret per deployment (a small map on the portal keyed by a `source` name), a leak affects one deployment only, and rotation is one config line on each side.

Only Pending rows are auto confirmed. `PayConfirm = 1` (Not Confirm) means an accountant deliberately marked it and emailed that, so the system treats it like Cancel and leaves it to a person.

Matching by money first and counting after is what resolves the known duplicates: the pair with identical rows stays manual, and the pair with different amounts is resolved by the utility's own amount and currency.

## Feature design

**Data model sketch**:

Portal: no change. `accounts` is read (`Id`, `InvoiceDetails`, `PaidAmount`, `CurrencyId`, `PayConfirm`, `OrderCode`, `SpId`) and updated (`PayConfirm`, `DateUpdated`). `users.Email` is read for the email.

Utility: four new nullable columns on `payments`.

| Column | Type | Meaning |
|---|---|---|
| `portal_notified_at` | timestamp, null | Set when the portal answered 200 or 409, or when delivery was given up. Null means still to send. |
| `portal_attempts` | unsigned small integer, default 0 | Number of tries. |
| `portal_next_attempt_at` | timestamp, null | When the next try is due. |
| `portal_last_error` | varchar(255), null | Last failure reason. |

Index: `(status, portal_notified_at, portal_next_attempt_at)`. No new tables, no foreign keys.

**State transitions** (utility, per payment, after it is `completed`):
`to send` (portal_notified_at null) → `delivered` (200, 409) or → `retry` (404, 5xx, timeout, 401: attempts + 1, next attempt later) → `delivered` or → `given up` (48 hours after paid_at, notified_at set and last_error kept).

**API surface** (portal):
| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `/payhook/completed` | POST | headers `X-Payhook-Source`, `X-Payhook-Timestamp` (unix seconds), `X-Payhook-Signature` (hex); JSON body: `event_id`, `uuid`, `short_code` (opt), `reference`, `reference_code`, `amount` (int cents), `currency` (3 letters), `paid_at`, `provider`, `brand_id` | JSON `{result, reason?}` where result is `confirmed`, `already_confirmed`, or `no_match` | HMAC signature | 401 unauthorized, 405 not POST, 400 bad body, 413 too large, 404 `not_found`, 409 `amount_mismatch`, `ambiguous` or `rejected` |

Extra header: `X-Payhook-Source` (the deployment name, for example `prism`), used to pick the secret.

Signature: `hex(hmac_sha256(secret_for_source, timestamp + "." + rawBody))`, compared with `hash_equals`. Body limit 16 KB. Unknown JSON fields are ignored.

Response bodies (always JSON, nothing else echoed):
| Status | Body |
|---|---|
| 200 | `{"result":"confirmed"}` or `{"result":"already_confirmed"}` |
| 400 | `{"result":"error","reason":"bad_body"}` (not JSON, or `uuid`, `amount` (int), `currency` (3 letters) missing) |
| 401 | `{"result":"error","reason":"unauthorized"}` (same for bad signature, stale timestamp, unknown source) |
| 404 | `{"result":"no_match","reason":"not_found"}` |
| 405 | `{"result":"error","reason":"method"}` |
| 409 | `{"result":"no_match","reason":"amount_mismatch"}`, `"ambiguous"` or `"rejected"` |
| 413 | `{"result":"error","reason":"too_large"}` |

Matching rule, in order:
1. Keys: the `uuid`; and, if `short_code` is present, the text `/p/<short_code>/<reference>`.
2. Candidates: all `accounts` rows whose `InvoiceDetails` contains a key (escaped `LIKE`), de duplicated by `Id`, leaving out rows with `Status` other than 1 and rows that have a record in `refund`.
3. No candidates: 404 `not_found`.
4. Money matching candidates, compared in PHP (not SQL): remove commas and spaces from `PaidAmount`, require a number, then `(int) round((float) value * 100) === amount`; and the row's mapped currency equals `currency` (uppercased).
5. None: 409 `amount_mismatch`. More than one: 409 `ambiguous`.
6. Exactly one: if `PayConfirm = 2` then 200 `already_confirmed`; if `PayConfirm` is 1 or 3 then 409 `rejected`; if 0, run `UPDATE accounts SET PayConfirm = 2, DateUpdated = today WHERE Id = ? AND PayConfirm = 0`. Affected rows 1 means 200 `confirmed` and send the email; affected rows 0 means a concurrent delivery or a person acted first, so re read the row and answer 200 `already_confirmed` if it is 2, else 409 `rejected`.

Implementation notes (portal): the file must be named exactly `application/controllers/Payhook.php` (class `Payhook`, method `completed`), outside `admin/`, with no session check in its constructor. Existing routing and `.htaccess` map `/payhook/completed` to it, so `routes.php` does not change. The runtime is PHP 7.4 (no `str_contains`, `match` or named arguments). Read the raw body once with `$this->input->raw_input_stream`, reject over 16384 bytes, verify the signature on that exact string, and only then decode it. Answer with `set_status_header()` and a JSON content type. `DateUpdated` is `date('Y-m-d')` with the PHP default timezone, as in `Accounts::paymentconfirmed`; do not set a timezone. Email: subject `From Accountant`, from the same sender as the manual flow, text `The Payment Of <PaidAmount> against the <OrderCode> has been Confirmed`; skip it if the salesperson has no user row or no email.

**Value sourcing**:
| Action | Value produced / displayed | Source |
|---|---|---|
| Verify request | Expected signature | config `payhook_secrets[source]`, headers `X-Payhook-Source`, `X-Payhook-Timestamp`, `X-Payhook-Signature`, raw request body |
| Match row | Search keys | body `uuid`, and `/p/` + `short_code` + `/` + `reference` |
| Money check | Expected amount in portal units | body `amount` (cents) divided by 100 |
| Money check | Currency of the row | `accounts.CurrencyId` mapped through config `payhook_currency_map` (id to code) |
| Confirm row | `DateUpdated` | server date `Y-m-d` (same as the manual flow) |
| Email | Recipient | `users.Email` where `users.Id = accounts.SpId` |
| Email | Amount and order code in text | `accounts.PaidAmount`, `accounts.OrderCode` |
| Utility delivery | `event_id` | built as `payment.completed:<uuid>` |
| Utility delivery | `amount`, `currency` | `payments.amount` (cents), `payments.currency` |
| Utility delivery | `reference` | the existing formatted reference (prefix plus 6 digit number) |
| Utility delivery | `paid_at` | `payments.paid_at` in ISO 8601 |
| Utility selection | Start cutoff | env `PORTAL_WEBHOOK_START` (`Y-m-d`, app timezone), compared with `paid_at` (or `updated_at` when `paid_at` is null) |
| Utility delivery | Retry window and delay | 48 hours after `paid_at`; delay `min(2^attempts, 60)` minutes; 10 second timeout; 50 payments per run |
| Utility delivery | Source name | env `PORTAL_WEBHOOK_SOURCE`, sent in `X-Payhook-Source` |

**Key invariants**:
- A row is confirmed only by a verified message, exactly one money matching row, and only from `PayConfirm = 0`.
- Rows with `PayConfirm` 1 or 3 are never changed by this feature.
- No confirmed row is ever set back by this feature.
- The update is conditional (`PayConfirm = 0`), so two overlapping deliveries cannot both confirm or both email.
- The utility sends nothing for soft deleted payments, and nothing before `PORTAL_WEBHOOK_START`.

**Security model**:
- The endpoint is public but only acts on a valid HMAC signature with a fresh timestamp. A bad signature gets 401 with no detail.
- One secret per deployment (a map on the portal keyed by the `source` name). Rotation is one config line at both ends. The signature is checked before any database query, and every 401 returns the same body.
- `PORTAL_WEBHOOK_URL` must be `https://` (the utility refuses anything else), so the body and amount are not exposed.
- Payments scope: no card data is sent or stored. A forged message also needs a real uuid, the exact amount and the exact currency.
- The endpoint does not use the admin login. If the portal owner turns on CSRF protection later, they must exclude `payhook/completed`.
- Rate limiting is left to the web server, because CodeIgniter 3 has none built in.

**Configuration required**:
- Portal, new file `application/config/payhook.php` (keep the real file out of git, commit a `payhook.example.php`): `payhook_secrets` (source name to secret), `payhook_currency_map` (currency_type id to code, for example `1 => USD, 2 => EUR, 3 => GBP, 4 => PKR, 5 => INR, 6 => AED, 7 => AUD, 8 => SAR, 9 => CAD, 10 => QAR`), `payhook_smtp` (the same mail settings the manual Confirm uses).
- Utility, per deployment: `PORTAL_WEBHOOK_URL` (the portal `.../payhook/completed`, https only), `PORTAL_WEBHOOK_SECRET`, `PORTAL_WEBHOOK_SOURCE` (this deployment's name), `PORTAL_WEBHOOK_START` (a `Y-m-d` date, only payments completed on or after it are sent). Read through a new `config/portal.php`, not `env()` in code.
- Utility: the host cron must run `php artisan schedule:run` every minute (already needed for the existing sweeps).

**Critical test scenarios**:
- Happy path: signed message for a Pending row with matching uuid, amount and currency, the row becomes `PayConfirm = 2` and the salesperson is emailed, verifies **AC-1**, **AC-3**, **AC-7**
- Happy path (short link): row whose `InvoiceDetails` has `/p/<short_code>/<REF>` is confirmed, verifies **AC-2**
- Repeat: the same message again answers `already_confirmed` and sends no second email, verifies **AC-4**
- Security: wrong signature, a timestamp 10 minutes old, and a GET are all rejected with nothing changed, verifies **AC-5**
- Not matched: unknown uuid gives 404; amount off by one cent gives 409; a row with `PayConfirm` 1 or 3 gives 409 `rejected`; a refunded row is ignored, verifies **AC-6**
- Amount parsing: `PaidAmount` of `1,200.00` matches 120000 cents; a non number or an unmapped `CurrencyId` is a mismatch, verifies **AC-3**
- Known data: the `ADST-001153` pair gives 409 `ambiguous`; the `ADST-001072` message with 600 GBP confirms only row 39, verifies **AC-11**
- Email failure: SMTP down still returns `confirmed` and keeps the row confirmed, verifies **AC-7**
- Utility delivery: a completed payment is delivered and marked, verifies **AC-8**
- Utility failure: portal returns 500, a 404, an HTML page and a 401; attempts grow, the next attempt moves later (1, 2, 4 ... 60 minutes), and after 48 hours it gives up, verifies **AC-9**
- Utility off switch: an empty URL, secret or source means no HTTP call, and an `http://` URL is refused, verifies **AC-10**

## Build plan

Build approach: none recorded in `AGENTS.md`, so this plan uses end to end slices (Tracer Bullet): first a thin working path from utility to portal, then the edge rules. The portal tasks (A) and utility tasks (B) are in two repositories and can be built in parallel once the message contract above is agreed.

A. Portal (this repository)
0. Before building, run a one off check on historical data: join portal rows that have a payhub link to the utility's payments and report how many match on amount and currency. If many do not (card fees, surcharges), pause and revisit the money rule, satisfies **AC-3**
1. Add `application/config/payhook.example.php` and the (git ignored) `payhook.php`, with the secret, currency map and SMTP settings, satisfies **AC-3**, **AC-5**
2. Create `application/controllers/Payhook.php` with `completed()`: POST only, body limit, signature and timestamp check, JSON parsing, satisfies **AC-5**
3. Add the match and confirm logic (keys, candidates, money match, conditional update, response codes), satisfies **AC-1**, **AC-2**, **AC-3**, **AC-4**, **AC-6**, **AC-11**
4. Add the confirmation email (best effort, never changes the response), satisfies **AC-7**
5. Write a signed fake message test script (PHP, run from the command line against `sales_portal.test`) covering the critical scenarios including the duplicate data cases, satisfies **AC-1** to **AC-7**, **AC-11**

B. Utility (payment utility repository, same code for all deployments)
6. Migration adding the four `portal_*` columns and the index, satisfies **AC-8**, **AC-9**
7. `config/portal.php` reading the four env values, and the `portal:deliver-completed` command: select due completed payments (not soft deleted, `paid_at` or `updated_at` on or after the start), sign with a fresh timestamp each try, post with a 10 second timeout and no redirect following, treat only a JSON reply with a known result as an answer, update the columns, log the first 401 as a warning, satisfies **AC-8**, **AC-9**, **AC-10**
8. Schedule the command every minute with `withoutOverlapping(10)` in `routes/console.php`, 50 payments per run, satisfies **AC-8**
9. Pest tests with `Http::fake()` for success, 409, 404, 500, timeout, give up at 48 hours and the off switch, satisfies **AC-8**, **AC-9**, **AC-10**

C. Rollout
10. Deploy the portal files, set the secret, then enable one utility deployment with `PORTAL_WEBHOOK_START` set to the go live date, watch the first real payments, then enable the others, satisfies **AC-8**

## Consequences

**Positive**:
- Accountants only handle exceptions; confirmation happens within about 2 minutes of payment.
- Portal change is small and has no schema change.
- Retries cover portal downtime, and nothing is lost if a utility webhook job fails.
- Ambiguous or mismatched payments are never guessed; they stay on the manual list.

**Negative / tradeoffs**:
- No trace on the portal of which payments were auto confirmed (a choice made for simplicity).
- A 409 is final: if a salesperson later fixes the amount or the link, the payment is not retried and stays on the manual list. Only the portal `error_log` line shows it happened.
- A payment that completes before the salesperson pastes the link into the portal is retried (404) for up to 48 hours and then needs a manual confirm.
- Bank transfers and rows without a payhub link remain manual.
- Utility delivery uses a one minute scheduler, so it depends on cron running.
- A refund or dispute after Completed is not reflected; the portal never reverses a confirmation. A refund made on the utility before delivery is still sent, and only the portal's own `refund` record (if any) stops it.
- Each new deployment needs its own secret and source name added to the portal config.

**Neutral**:
- The portal controller sits outside `admin/` and has its own auth (signature), which is a new pattern in this codebase.
- The portal owner must keep `payhook.php` (secret) out of version control.

## Follow-up

- [ ] Consider logging confirmations on the portal too (only refused messages are logged today).
- [ ] Move the SMTP username and password out of `Accounts::paymentconfirmed` into config and reuse them in `Payhook`, and rotate that password, because it is already in the repository history.
- [ ] Ask whoever owns the data to fix the known duplicates: `ADST-001153` (orders 19 and 20) and the link on order 6 (`ADST-001072`).
- [ ] If CSRF protection is ever enabled in `config.php`, exclude `payhook/completed`.
- [ ] Agree and record the message contract and the response codes in the utility repository as well, so both sides stay in step.
- [ ] After building, run the sync step so `AGENTS.md` mentions the Payhook endpoint and its config.
