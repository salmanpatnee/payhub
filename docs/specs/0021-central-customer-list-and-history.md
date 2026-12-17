# 0021. Central dashboard customer list and payment history

**Date**: 2026-12-16
**Status**: In Progress

## Summary

The central dashboard already shows "1 new, 1 existing" customers for each deployment. This spec makes those numbers clickable. PayHub gets two new read only endpoints: a paged list of the customers behind those counts, and the full payment history of one customer, including every payment attempt and how it ended. The dashboard adds a Customers card with a paginated table on its deployment page (for example `/deployments/ebit`), and a row click opens that customer's history. No tables change. The same bearer token as the summary is used, so the spec adds a switch that keeps the new endpoints off until a deployment opts in.

## Context

Spec 0008 gave the dashboard counts only. Its contract states the reply never holds names, emails or reference codes, and the dashboard can only say how many customers exist, not who they are. Staff now want to see who the new and existing customers are, and what happened on each of their payments, including failed tries.

PayHub has no customer record. A customer is the trimmed, lowercased `client_email`, the same rule the summary uses for its `customers` count. A "payment attempt" is stored in two ways. Eight providers (Stripe, Revolut, Square, Viva, Whop, Clover, Dodo, Paddle) write to the shared `payment_attempts` table (spec 0016). Five providers (MPGS, Authorize.net, NMI, Kurv, Worldpay) keep their own attempt tables, each with its own columns and status words. Some of those columns hold raw gateway text that is marked for operators only.

Each deployment is its own PayHub with its own database and token. The dashboard talks to one deployment at a time, so history is per deployment. The summary endpoint allows 6 calls a minute per token, which is far too low for paging and clicking through a table.

## Requirements

**User stories**:
- As dashboard staff, I want to click "new" or "existing" on a deployment and see which customers those are, so that I know who they are.
- As dashboard staff, I want to open a customer and see every payment they made with the outcome of each attempt, so that I can answer "why did this payment fail".
- As a PayHub operator, I want the personal data endpoints off until I turn them on, and every call recorded, so that exposing emails is a deliberate step.

**Acceptance criteria** (the contract, each criterion is IDed and independently checkable):
- **AC-1**: `GET /api/central/v1/customers` with a valid token returns 200 with `contract_version`, `deployment`, `generated_at`, `timezone`, `window` (`name`, `from`, `to`), `data` (the rows) and `meta` (`page`, `per_page`, `total`, `last_page`).
- **AC-2**: Both new endpoints sit behind the same checks as the summary, in the same order: HTTPS check (403), token check (401), and the same bearer token and two slot rotation. They answer 404 with no body detail when `CENTRAL_API_CUSTOMERS_ENABLED` is false, so a deployment can switch the personal data off. **Amended 2026-12-16**: the default is now true (on), so ten deployments need no per server setting.
- **AC-3**: The list contains exactly the customers behind the summary badge. For every window, `meta.total` with `type=all` equals `customers.new + customers.existing` in the summary, `type=new` equals `customers.new`, and `type=existing` equals `customers.existing`. Both use one shared code path, not two copies of the rule. For `all_time`, `type=existing` returns an empty list.
- **AC-4**: `window` accepts `today`, `this_month`, `last_30_days` and `all_time`, the same names and the same edges as the summary (cut in `CENTRAL_TIMEZONE`). It defaults to `today`. `type` accepts `new`, `existing` and `all` and defaults to `all`. Any other value returns 422 `{"error":"invalid_request"}`.
- **AC-5**: Each row has `email` (lowercased, trimmed), `name` (the client name on the customer's most recent completed payment, or null), `is_new` (bool), `payments_count` (completed payments paid inside the window), `paid` (whole cents per currency `usd`, `gbp`, `pkr`, always present, never added across currencies, inside the window only) and `last_paid_at` (ISO 8601 in `CENTRAL_TIMEZONE`). Payments with no email and deleted payments are never included.
- **AC-6**: Rows are sorted by `last_paid_at` newest first, then by email. `page` starts at 1, `per_page` defaults to 25 and is capped at 100 (a larger value is lowered to 100, not rejected).
- **AC-7**: `search` (up to 100 characters) matches rows whose email or latest name contains the text, case insensitive. `%` and `_` in the text are matched literally. Search narrows the list and `meta.total` but never changes who counts as new or existing.
- **AC-8**: `GET /api/central/v1/customers/history?email=...` returns 200 with `customer` (`email`, `name`, `payments_count` all time completed, `paid` lifetime cents per currency, `first_paid_at`, `last_paid_at`), `payments_total` and `payments`.
- **AC-9**: `payments` holds every non deleted payment for that email in any status (completed, pending, failed, cancelled, expired), newest created first, at most 100. Each has `reference` (the code staff see in PayHub: the payment account's prefix, a dash and the 6 digit zero padded reference code, for example `ACME-001234`, or `#001234` when the account has no prefix), `brand` (brand name or null), `provider`, `amount` (cents), `currency`, `status`, `expired` (bool), `created_at`, `paid_at`, `attempts_total` and `attempts`. It never contains account names, provider keys or ids, links, proof screenshots, card details or IP addresses.
- **AC-10**: Every payment's `attempts` is built from the right source for all thirteen providers: the shared `payment_attempts` table for Stripe, Revolut, Square, Viva, Whop, Clover, Dodo and Paddle, and each older provider's own table for MPGS, Authorize.net, NMI, Kurv and Worldpay. Every row has the same three fields: `at` (ISO 8601), `status` (`succeeded`, `failed`, `pending`, `unclear` or `cancelled`) and `reason` (a short plain label from a fixed list). Raw gateway text, response codes, AVS/CVV/3DS letters, request and response bodies and client browser labels are never returned.
- **AC-11**: Attempts are newest first, at most 50 per payment, and `attempts_total` always holds the real count so the dashboard can say "showing 50 of 212". Status lookups that only repeat "still pending" (Kurv and Worldpay lookups) are not counted as attempts.
- **AC-12**: `email` is required, must be a valid email, and is trimmed and lowercased before matching. A missing or invalid email returns 422 `{"error":"invalid_request"}`. A valid email with no non deleted payment returns 404 `{"error":"customer_not_found"}`.
- **AC-13**: The two new endpoints share one rate limit of 30 calls a minute per token, counted separately from the summary's 6, so paging never blocks the 5 minute summary poll. The 30 per minute per IP limit before the token check still applies. Over the limit returns 429 with `Retry-After`.
- **AC-14**: Every call that reaches the token check writes one `central_audit` line with time, endpoint name, result, token slot, IP, duration and, for history, `email_hash` (an HMAC of the email keyed with `APP_KEY`). The email, the search text and the token are never logged.
- **AC-15**: The new endpoints perform no database writes and are not cached. Existing summary behaviour, its 6 per minute limit and its 60 second cache are unchanged.
- **AC-16**: A failure while building a reply returns 503 `{"error":"customers_unavailable"}` with no detail, reported through the normal Sentry and log path. It is never an HTML page.
- **AC-17**: `docs/integrations/central-dashboard-api.md` documents both endpoints and states clearly that they carry personal data and sit behind the on by default switch. Sample JSON files exist for both replies, and a test fails if a real reply drifts from its sample key structure.

## Options considered

### Option 1: Read only endpoints in PayHub, called on demand by the dashboard

Two new GET endpoints next to the summary. The dashboard asks for a page when staff open the Customers card, and for a history when they click a row.

**Pros**:
- Reuses the token, middleware, audit log and contract file that already work.
- Data is always current and only moves when a person looks at it.
- The counting rule stays in one place, so the list cannot disagree with the badge.

**Cons**:
- Each page is a live query, so a large deployment pays for every click (bounded by paging and the rate limit).
- Personal data crosses to the dashboard on request, behind a token that already exists.

### Option 2: PayHub pushes customer and attempt events to the dashboard

PayHub sends an event for every payment and attempt, and the dashboard builds its own customer table.

**Pros**:
- The dashboard can search and join across deployments in its own database.

**Cons**:
- Needs a retry, ordering and backfill story, like the portal push in spec 0020.
- Copies every customer's email and every attempt into a second system, even when nobody looks.
- Counts in the dashboard could drift from PayHub's rule.

### Option 3: Dashboard reads each deployment's database directly

**Pros**:
- No new PayHub code.

**Cons**:
- Opens production databases to another system, bypasses the audit log, and ties the dashboard to PayHub's table layout. Not acceptable for payment data.

## Decision

**Chosen option**: Option 1: Read only endpoints in PayHub, called on demand by the dashboard

PayHub adds `GET /api/central/v1/customers` and `GET /api/central/v1/customers/history`, behind the existing token and an opt in switch, with the list built from the same code as the summary's customer counts.

**Implementation skills**: `laravel-best-practices` (`laravel/boost`, `.claude/skills/laravel-best-practices/`) · `pest-testing` (`laravel/boost`, `.claude/skills/pest-testing/`)

## Rationale

The dashboard needs to answer a question when a person asks it, so a pull on demand fits better than a push that copies everything all the time. Option 1 reuses the guarded door spec 0008 built and keeps one counting rule, which is what makes the list match the badge.

The engineer chose to reuse the summary token instead of a separate token for personal data. A separate scope would have kept a leaked summary token counts only. Because that protection is gone, the opt in switch (`CENTRAL_API_CUSTOMERS_ENABLED`, off by default at first, changed to on by default on 2026-12-16) and the hashed email audit line are added to keep exposing emails a deliberate, traceable step. Splitting the token later is a small change if needed.

Attempt reasons come from a fixed list of labels, not from the stored text. Several older tables hold raw gateway text marked operators only, and the shared log's free text could carry provider wording. A fixed list can never leak a card detail or a gateway internal, and the dashboard gets stable words to show. The cost is less detail than an operator sees on the PayHub payment page.

Decisions made while writing (RECOMMEND items), each with its runner up:
- **Shared code**: extract the window edges and the new/existing rule from `CentralSummary` into `CentralWindows` and `CentralCustomers`, used by the summary and the list. Runner up: copy the query into the list; rejected because the badge and list would drift.
- **Paging**: offset paging with a total count. Runner up: cursor paging; rejected because the dashboard table shows page numbers and volumes are small.
- **Unknown email**: 404 `customer_not_found`. Runner up: 200 with an empty list; rejected because the caller holds the token already, and a clear 404 is easier to handle.
- **Rate limit placement**: the token middleware takes the limit and a counter name as parameters, so the summary keeps 6 and the new routes get 30 on their own counter. Runner up: a second middleware; rejected as a near copy.
- **Attempt loading**: query each payment's own source tables with a limit of 50 and a count, at most 100 payments per call. Runner up: one grouped query with window functions; rejected because it depends on the hosting database version and the call is rare and rate limited.
- **Search on email**: `lower(trim(client_email))` cannot use the existing index, so lookups scan. Acceptable at today's volume; measure first (see Follow-up).

## Feature design

**Data model sketch**:
No new tables, columns or migrations. Reads `payments` (`client_email`, `client_name`, `reference_code`, `brand_id`, `provider`, `amount`, `currency`, `status`, `created_at`, `paid_at`, `expires_at`, `deleted_at`), `brands` (name), `payment_attempts`, `mpgs_charge_attempts`, `authorizenet_charge_attempts`, `nmi_charge_attempts`, `kurv_lookup_attempts` and `worldpay_charge_attempts` (with `worldpay_lookup_attempts` for terminal lookup results).

**State transitions**: none. Nothing changes a payment.

**API surface**:
| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `/api/central/v1/customers` | GET | `window`, `type`, `search`, `page`, `per_page` (all optional) | `window`, `data[]`, `meta` | Bearer token, opt in switch | 401, 403 https_required, 404 not enabled, 422 invalid_request, 429, 503 customers_unavailable |
| `/api/central/v1/customers/history` | GET | `email` (required) | `customer`, `payments_total`, `payments[]` with `attempts[]` | Bearer token, opt in switch | 401, 403, 404 not enabled or customer_not_found, 422 invalid_request, 429, 503 customers_unavailable |

**Attempt normalisation** (one mapper class per source, the only code that knows that source's field names):
| Normalised status | Meaning | Typical source words (confirmed against real rows at build) |
|---|---|---|
| `succeeded` | money taken | succeeded, approved, completed, captured |
| `failed` | refused or errored | failed, declined, refused, error |
| `pending` | started, held or waiting | sent, prepared, pending, held for review |
| `unclear` | outcome not known yet | unclear, timeout, duplicate reply |
| `cancelled` | stopped by the client or expired | cancelled, canceled, expired |

`reason` is picked from a fixed label list (for example "Card declined", "3D Secure failed", "Held for review", "Timed out, checking", "Cancelled by customer", "Payment succeeded"), keyed by the normalised status and the source's outcome or error class. When a source word is not recognised, the label falls back to the generic one for the normalised status. No source text is copied into `reason`.

**Value sourcing** (every value each action produces, computes, or displays names where it comes from):
| Action | Value produced / displayed | Source |
|---|---|---|
| list | window `from`, `to` | derived by `CentralWindows` from `window` and `CENTRAL_TIMEZONE`, same as the summary |
| list | row membership, `is_new` | `CentralCustomers`: group completed payments by `lower(trim(client_email))`, in window by `paid_at`, new when the first ever `paid_at` is inside the window |
| list | `name` | `client_name` of the customer's completed payment with the latest `paid_at` |
| list | `payments_count`, `paid` | completed payments in the window, count and `sum(amount)` per `currency` |
| list | `last_paid_at` | latest `paid_at` in the window |
| list | `meta.total`, `last_page` | count of rows after the `type` and `search` filters, and `ceil(total / per_page)` |
| list | `per_page` cap | constant 100, default 25 in `config('central.customers')` |
| history | matching payments | `payments` where `lower(trim(client_email))` equals the normalised `email` input, soft deleted excluded by the model |
| history | `customer.name` | `client_name` of the latest completed payment, else the latest payment |
| history | `customer.paid`, `payments_count`, `first_paid_at`, `last_paid_at` | all time completed payments for that email |
| history | `reference` | `Payment::formattedReferenceCode()` (`PREFIX-001234`, or `#001234` without a prefix), null shown as null. The account prefix is loaded with the account's `id` and `prefix` only |
| history | `brand` | `brands.name` through `brand_id`, null if none |
| history | `provider` | `Payment.provider` enum value |
| history | `expired` | status `pending` and `expires_at` in the past |
| history | `attempts[]` | the payment's source tables chosen by `Payment.provider`, mapped by the provider's mapper, `at` from `occurred_at` or `created_at` |
| history | `attempts_total` | count of the same rows before the cap of 50 |
| audit | `email_hash` | `hash_hmac('sha256', email, config('app.key'))`, shortened to 16 characters |
| both | `deployment`, `generated_at`, `timezone` | same sources as the summary |
| both | rate limit, switch | `central.customers_limit` (30) and `CENTRAL_API_CUSTOMERS_ENABLED` |

**Key invariants**:
- The list's customer set and new/existing split come from the same code as the summary badge. A test proves they agree for every window.
- Money is integer cents and never added across currencies.
- Only fixed vocabulary leaves PayHub as an attempt `reason`. No card, gateway, request or response data is returned.
- Soft deleted payments are never returned. Nothing is written.
- Adding a field is allowed in v1; removing or changing meaning needs v2.

**Security model**:
- Personal data scope: names and emails are personal data (GDPR and UK GDPR apply to GBP customers). No card data is read, so PCI scope does not widen.
- Same bearer token and rotation as the summary (spec 0008). The endpoints are off unless `CENTRAL_API_CUSTOMERS_ENABLED` is true, and HTTPS only in production.
- Anyone holding the summary token can read customer emails once the switch is on. This is accepted knowingly; rotate the token if it leaks.
- Every call is audited with an HMAC of the email, never the email, search text or token. Audit logs are required, not optional.
- Inputs are validated (email format, enum values, length caps), `LIKE` wildcards are escaped, and queries use bindings only.

**Configuration required**:
- `CENTRAL_API_CUSTOMERS_ENABLED` (default true, was false until 2026-12-16): set false to turn the two endpoints off.
- `config/central.php` `customers`: `per_page` default 25, max 100, `attempts_cap` 50, `payments_cap` 100, `rate_limit` 30. Read with `config()`, never `env()`.

**Critical test scenarios** (each maps to an acceptance criterion):
- Happy path: seed new and existing customers across windows, the list returns the right rows and totals, verifies **AC-1, AC-4, AC-5, AC-6**.
- Parity: for each window, list totals equal the summary's `customers` numbers, verifies **AC-3**.
- Search: `%` and `_` are literal, search leaves `is_new` unchanged, verifies **AC-7**.
- History with attempts for one payment of each of the thirteen providers, verifies **AC-8, AC-9, AC-10**.
- A payment with 60 attempts returns 50 and `attempts_total` 60, verifies **AC-11**.
- Raw gateway text, AVS letters and request bodies are absent from the reply, verifies **AC-10**.
- Unknown email gives 404, bad email gives 422, verifies **AC-12**.
- Switch off gives 404, no token gives 401, non HTTPS gives 403, verifies **AC-2**.
- 31st call in a minute gives 429 while the summary still works, verifies **AC-13**.
- Audit line has the hash and no email, verifies **AC-14**.
- Sample JSON drift test for both replies, verifies **AC-17**.
- Forced query failure gives 503, verifies **AC-16**.

## Build plan

Order follows end to end slices (no approach is recorded, so Tracer Bullet is assumed for production work).

1. Extract `CentralWindows` and `CentralCustomers` from `CentralSummary` with no change in output; the existing summary tests and sample drift test must still pass, satisfies **AC-3, AC-15**
2. Add the config keys and the `CENTRAL_API_CUSTOMERS_ENABLED` switch, extend `AuthenticateCentralToken` to take a limit and counter name, add the endpoint name and `email_hash` to the audit line, satisfies **AC-2, AC-13, AC-14**
3. Thin thread: route, controller and service for the list with window, type and paging, plus feature tests including parity with the summary, satisfies **AC-1, AC-3, AC-4, AC-5, AC-6**
4. Add list `search`, satisfies **AC-7**
5. History endpoint with customer block and payments (no attempts yet), validation and 404 or 422 handling, satisfies **AC-8, AC-9, AC-12**
6. Attempt mapper interface and registry, then the shared log mapper covering Stripe, Revolut, Square, Viva, Whop, Clover, Dodo and Paddle, with the fixed label list, the 50 cap and `attempts_total`, satisfies **AC-10, AC-11**
7. One mapper each for MPGS, Authorize.net, NMI, Kurv and Worldpay, tested against real row shapes from each table, satisfies **AC-10, AC-11**
8. Error handling (503 paths, Sentry report), satisfies **AC-16**
9. Update `docs/integrations/central-dashboard-api.md`, add the two sample JSON files and drift tests, satisfies **AC-17**
10. Run `provider-parity-check` across the thirteen providers, then run the Pest suite with `php artisan test --parallel`, satisfies **AC-10**

## Consequences

**Positive**:
- Staff can go from a badge number to the people behind it and the story of each payment, including failed tries.
- One counting rule feeds both the badge and the list, so they cannot disagree.
- A fixed label list keeps gateway text and card hints out of the dashboard for all thirteen providers.

**Negative / tradeoffs**:
- The summary token now unlocks personal data once the switch is on. A leaked token reveals customer emails, not just counts.
- Reasons are less detailed than what an operator sees on the PayHub payment page.
- Five older providers need their own mappers, so each new provider adds one more mapper to keep.
- Email lookups scan the payments table until an index or generated column is added.
- History is per deployment. The same person on two deployments appears twice, and any merge is the dashboard's job.

**Neutral**:
- The v1 contract text about "never returns names or emails" must be reworded to apply to the summary only.
- The dashboard stores nothing new from PayHub by default; what it keeps is its own decision.

## Follow-up

- [ ] Dashboard (separate utility): Customers card on the deployment page with a paginated table, window toggle, new and existing filter, search box and a history view opened by row click. The dashboard should show "showing N of M" for capped attempts and payments.
- [ ] Decide how long the dashboard may keep customer emails it receives, and whether it caches replies at all.
- [ ] Confirm the exact outcome words in each of the five older attempt tables against real rows before finalising the label list (step 7).
- [ ] Measure the history lookup on a production sized payments table. If slow, add a generated lowercase trimmed email column with an index.
- [ ] Decide whether Kurv and Worldpay lookup rows with a terminal result should appear as attempts or only the charge rows (the spec assumes terminal lookups appear).
- [ ] If a merged view across deployments is wanted later, it is built in the dashboard by calling each deployment; not part of this spec.
- [ ] Consider a separate token scope for personal data if the shared token becomes a concern.
