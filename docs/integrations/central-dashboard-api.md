# Central dashboard API, contract v1

**Owner**: PayHub (this repo). The central dashboard follows this file.
**Version**: v1, written 2026-10-26.
**Spec**: `docs/specs/0008-central-dashboard-summary-endpoint/index.md`
**Sample reply**: `docs/integrations/central-dashboard-sample.json` (a test checks that real replies have the same keys)

This file is the one agreement between a PayHub deployment and the central dashboard. If the reply shape must change in a way that breaks the dashboard, the version becomes v2 with a new path, and v1 keeps working until the dashboard has moved.

## What it is

One read only call that returns a small summary of one PayHub deployment: how many payment links exist per status, and how much money was collected or is waiting, per currency. The dashboard calls it about every 5 minutes for each deployment and saves the answer.

The summary returns counts and amounts only. It never returns client names, emails, reference codes, provider keys, account names or brand names. The customer list and history (spec 0021, below) are different: they carry personal data and are on by default and a deployment can turn them off.

## Request

```
GET https://<deployment host>/api/central/v1/summary
Authorization: Bearer <token>
Accept: application/json
```

- HTTPS only.
- Optional `from` and `to`, both `YYYY-MM-DD`, read in the deployment `timezone` (the one used for today and this month). Send both or neither. `from` is included, and `to` is included as a whole day, so the window runs from `from` 00:00 up to, not including, the day after `to` at 00:00. Rules: `from` is not after `to`, `to` is not after today, and the range is at most 366 days. Without them the reply is the four fixed windows. With them, `windows` holds only one window, `custom` (see `central-dashboard-custom-sample.json`). It has the same fields as any other window and the same counting rules. Replies are cached for 60 seconds per range.
- The token is a 64 character random string. PayHub stores only its SHA 256 hash. Each deployment has its own token.
- A deployment accepts two tokens at once (`current` and `next`) so a token can be replaced without downtime.

## Reply, 200

See the sample file for a full example.

| Field | Meaning |
|---|---|
| `contract_version` | Always `"v1"` on this path. |
| `deployment.key` | Short id of the deployment, for example `payhub1`. Set by the deployment. |
| `deployment.name` | Friendly name. |
| `deployment.app_release` | Short code release id of the running PayHub, or null. Useful to spot an older deployment. |
| `generated_at` | When the summary was built (ISO 8601, with offset). The reply can be cached for up to 60 seconds, so this may be up to 60 seconds old. |
| `timezone` | Time zone used to cut days and months. `Asia/Karachi` for now. |
| `windows` | Four windows: `all_time`, `today`, `this_month`, `last_30_days`. With `from` and `to`, only `custom`. |

### A window

| Field | Meaning |
|---|---|
| `from`, `to` | Window edges, start included, end excluded, in `timezone`. Both null for `all_time`. `today` ends tomorrow 00:00. `this_month` ends on the 1st of next month. `last_30_days` is today and the 29 days before it. |
| `links.total` | Payment links created in the window. |
| `links.pending`, `completed`, `failed`, `cancelled` | The same links split by their current status. They add up to `total`. `failed` means status `failed` only. A declined card attempt does not make a link `failed`. |
| `links.expired` | Pending links whose expiry time has passed. This is a part of `pending`, not extra. |
| `customers.new` | Customers whose first ever completed payment was paid inside the window. |
| `customers.existing` | Customers who had a completed payment before the window and at least one inside it. Always 0 for `all_time`. |
| `money.completed.<currency>` | Money actually paid in the window, in whole cents (1500 means 15.00). Includes links created earlier. |
| `money.paid_count` | How many payments were paid in the window. |
| `money.pending.<currency>` | Money on pending links created in the window, in whole cents. |

Currency keys are lowercase: `usd`, `gbp`, `pkr`. All three are always present, with 0 when empty. A new currency key may appear in future; the dashboard must accept unknown currency keys.

## How to read the numbers (important)

- **Links and money use different dates.** Links are placed by when they were created. Money is placed by when it was paid. A link made yesterday and paid today counts in yesterday's `links` and in today's `money.completed`. So `links.completed` and `money.paid_count` for the same window can differ.
- **Never add currencies together.** Sum each currency on its own across deployments.
- **A link is not an attempt or a payment.** Each link is one row. A client may try several times on the same link. Attempts are not in v1.
- **Customers are whole numbers, once each.** A customer is the client email, trimmed and lowercased (PayHub has no customer id). Only customers with a completed payment paid inside the window count, placed by paid time like money. Payments with no email and deleted payments are skipped. The same customer can be `new` in one window and `existing` in a bigger or later one, so do not add `customers` across windows. Across deployments the same person may be counted once per deployment. Counts only, never emails.
- **Deleted payments are not counted.**
- **Adding up deployments:** add `links.*` and each currency's cents across the latest good reply of each deployment. Each reply is a full recount, so nothing is added over time.

## Errors

| Status | Body | Meaning |
|---|---|---|
| 401 | `{"error":"unauthenticated"}` | Missing or wrong token. |
| 403 | `{"error":"https_required"}` | The request was not HTTPS. |
| 404 | empty or standard not found | The endpoint is not turned on for this deployment. |
| 422 | `{"error":"invalid_range"}` | Only one of `from` and `to`, a bad date format, `from` after `to`, `to` in the future, or a range over 366 days. The customer list also uses this body for a bad `from` or `to`. |
| 429 | standard, with `Retry-After` | Too many calls. Limit is 6 per minute per token (30 for the customer endpoints). |
| 503 | `{"error":"summary_unavailable"}` | PayHub could not build the summary. Try again later; keep the last good reply. |

The dashboard must treat any non 200 reply as "unavailable", keep the last good reply, and mark it stale.

## Limits and logging

- 6 calls per minute per token, and 30 per minute per IP address before the token check.
- Every call is written to PayHub's audit log (time, endpoint, result, token slot, IP, duration). A summary or customer list call with a range also logs `from` and `to`. The token is never logged. The customer endpoints add an `email_hash` (see below), never the email.

## Change rules

- Adding a field is allowed in v1.
- Removing a field, renaming it, or changing what it means needs v2.
- The sample JSON and this file change together, in the same commit as the code.

## Customer list and history (spec 0021)

**These two endpoints carry personal data** (client names and emails, GDPR and UK GDPR apply to GBP customers). They are on by default. A deployment turns them off with `CENTRAL_API_CUSTOMERS_ENABLED=false`, and they then answer 404. They use the same bearer token, HTTPS check and token rotation as the summary, so anyone holding the summary token can read customer emails while the switch is on. Rotate the token if it leaks. Nothing is written and nothing is cached.

**Samples**: `central-dashboard-customers-sample.json`, `central-dashboard-customers-custom-sample.json` (a list with a range) and `central-dashboard-customer-history-sample.json` (tests check that real replies have the same keys).

### List: `GET /api/central/v1/customers`

| Query | Values | Default |
|---|---|---|
| `window` | `today`, `this_month`, `last_30_days`, `all_time` (same names and edges as the summary) | `today` |
| `from`, `to` | Optional day range, `YYYY-MM-DD`, both or neither, read in the central timezone, both days included. `to` cannot be after today and the range is at most 366 days. When sent they replace `window`, and `window.name` is `custom` (`window.from` is the first day 00:00, `window.to` is the day after `to` 00:00, end not included). Same rules as the summary. | none |
| `type` | `new`, `existing`, `all` | `all` |
| `search` | up to 100 characters, matches email or latest name, `%` and `_` are literal | none |
| `page` | 1 and up | 1 |
| `per_page` | 1 to 100 (a bigger number is lowered to 100) | 25 |

The list holds exactly the customers behind the summary badge. For every window, `meta.total` with `type=all` equals `customers.new + customers.existing`, `type=new` equals `customers.new`, `type=existing` equals `customers.existing`. For `all_time`, `existing` is empty. Search narrows the list and `meta.total`, never who counts as new or existing.

Each row: `email` (lowercased, trimmed), `name` (client name on the latest completed payment, or null), `is_new`, `payments_count` and `paid` (inside the window only, whole cents per currency, never added across currencies) and `last_paid_at`. Rows are sorted by `last_paid_at` newest first, then email.

### History: `GET /api/central/v1/customers/history?email=...`

`email` is required and must be a valid email; it is trimmed and lowercased. Reply: `customer` (all time totals), `payments_total` and `payments` (every non deleted payment in any status, newest created first, at most 100). Each payment has `reference`, the same code staff see in PayHub: the payment account's prefix, a dash and 6 digits (`ACME-001234`), or `#001234` when the account has no prefix. Show it as sent. Each payment also has `attempts` (newest first, at most 50) and `attempts_total` (the real count, so show "showing 50 of 212"). An attempt has only `at`, `status` (`succeeded`, `failed`, `pending`, `unclear`, `cancelled`) and `reason`, a short label from a fixed list. Raw gateway text, response codes, AVS/CVV/3DS letters, request and response bodies and browser labels are never returned. Kurv and Worldpay status lookups that only repeat "still pending" are not counted as attempts. History is per deployment; merging deployments is the dashboard's job.

### Errors for the two endpoints

| Status | Body | Meaning |
|---|---|---|
| 401 | `{"error":"unauthenticated"}` | Missing or wrong token. |
| 403 | `{"error":"https_required"}` | Not HTTPS. |
| 404 | empty | The customer endpoints are not turned on. |
| 404 | `{"error":"customer_not_found"}` | History only: no non deleted payment for that email. |
| 422 | `{"error":"invalid_request"}` | Bad `window`, `type`, `search`, `page`, `per_page` or `email`. |
| 422 | `{"error":"invalid_range"}` | List only: a bad `from` or `to` (see the summary errors). |
| 429 | standard, with `Retry-After` | More than 30 calls a minute per token (counted apart from the summary's 6). |
| 503 | `{"error":"customers_unavailable"}` | PayHub could not build the reply. Try again later. |

### Audit

Every call that reaches the token check writes one `central_audit` line. History adds `email_hash`: the first 16 characters of an HMAC (SHA 256, keyed with `APP_KEY`) of the lowercased email. The email, search text and token are never logged.

## Temporary brand export (spec 0022)

**This is a short lived exception to "never returns brand names".** Brands now live in PayHub Central. So Central can copy this deployment's existing brands once, PayHub has `GET /api/central/v1/brands`. It is removed after every deployment is imported.

- Same bearer token, HTTPS check and audit line as the summary, with its own rate limit counter (6 a minute). Off (404) when no token hash is set.
- Reads only, writes nothing. Returns every brand, archived ones included, sorted by name.
- Reply 200: `{"contract_version": "v1", "brands": [{"slug", "name", "website_url", "primary_color", "secondary_color", "logo_url"}]}`. `logo_url` is the public absolute URL of the logo on this deployment, or `null`.
- A database failure gives 503 `{"error":"brands_unavailable"}`.

### Brands changed ping (spec 0022)

`POST /api/central/v1/brands/changed`, same bearer token, own counter of 12 a minute, no body. Central sends it a few seconds after a brand is added, edited, archived or restored. It answers `202 {"accepted":true}` at once, then this deployment pulls Central's brand list. It changes nothing by itself, and an hourly pull is the safety net if a ping is lost.
