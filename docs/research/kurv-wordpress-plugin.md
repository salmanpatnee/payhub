# Kurv payment gateway — technical reference for a WordPress/WooCommerce plugin

This is a gateway-agnostic engineering reference extracted from a working Laravel implementation of Kurv's hosted-payment-page (Merchant API) integration. It describes the integration mechanics only — API calls, field names, status logic, security model — with no framework-specific code, so a WordPress/WooCommerce plugin developer can re-implement the same behavior in plain PHP. Everything below has been checked against Kurv's live sandbox (not just the docs, which disagree with the live API in places — see section 11).

There is already a third-party WooCommerce plugin (`Paysley/kurv-woocommerce`) with known bugs; this doc also captures what was wrong with it so a new or patched plugin avoids the same mistakes (section 12).

## 1. Overview

Kurv (KurvPay), Merchant API product, is a **hosted-payment-page, redirect-based** gateway: the merchant site never collects card data. Instead:

1. The merchant server asks Kurv's API to create a "payment request" for a specific order/amount.
2. Kurv replies with a URL to its own hosted payment page.
3. The merchant redirects the buyer's browser to that URL.
4. The buyer enters card details on Kurv's page (not the merchant's).
5. Kurv redirects the buyer back to a merchant-chosen URL, and separately POSTs a notification to a merchant-chosen callback URL.

Because the card is entered entirely on Kurv's own page, the merchant's PCI DSS exposure is the lightest tier (SAQ A) — confirm this in writing with Kurv or the acquirer before going live, it is not formally documented by Kurv.

**Critical fact that drives the whole design: Kurv's callback is NOT signed.** There is no signature header, no shared secret, no documented sender IP allowlist for this product (the separate "Gateway" product does sign its webhooks, but the hosted-page Merchant API does not). This means the callback body can be forged by anyone who guesses or leaks the callback URL, so **the callback must never be trusted to decide payment status**. It may only be used as a hint that triggers a server-to-server read-only lookup against Kurv's own API; only that lookup's answer may ever mark an order paid. This is the same "scoped exception to webhook-trust" pattern used elsewhere for Mastercard Gateway Services (MPGS) and Authorize.net style gateways: webhook/callback triggers a check, never a write.

## 2. Account / merchant configuration

Per connected Kurv merchant account, store:

| Field | Notes |
|---|---|
| Account name / label | Display only |
| Reference prefix | Optional, used to prefix the order reference sent to Kurv — helps tell orders from different sites/stores apart in Kurv's dashboard |
| **API key** | **Secret.** Format `kp_test_...` for sandbox, `kp_live_...` for production. Must be stored encrypted at rest (e.g. WordPress: never in plain `wp_options`; use a secret store or at minimum encrypt the option value), never logged, never sent to the browser. Only expose a boolean "key is set" flag to the admin UI, never the key itself. |
| Environment | `sandbox` or `production`. **The key prefix must match the environment** — reject `kp_test_...` keys against `production` and vice versa (Kurv itself does not enforce this, so validate it in the plugin). |
| Active/inactive flag | A merchant can disable a configured account without deleting it; an inactive account must refuse to create new payment requests. |

**Where the key comes from:** the merchant logs into `kurv.app` (their Merchant Portal / dashboard), connects their account to a Developer Portal "app" (`developer.kurv.app`), and the app must be in "Published" state with the merchant shown as "Connected". The API key then comes from that connection. There is no self-serve API key generation page described in Kurv's docs beyond this app-connection flow.

**Plan tier gotcha (important, causes production failures):** creating a payment request (`POST /payment-requests`) is gated behind Kurv's "Invoicing" feature, which is **not included in the free Start plan**. A merchant on Start gets HTTP 422 `"Your tier does not give you permission to access this resource 'Invoicing'. Please upgrade your tier plan."` in production — but the **sandbox does not enforce this**, so a plugin that only ever tested in sandbox will silently fail the moment it goes live. The plugin should surface this exact failure mode clearly to the merchant (e.g. in a "Test connection" button's error message) rather than a generic "payment failed".

**Connectivity test ("Test connection") call:** a cheap read-only call to verify a key works before saving it:

```
GET /payments?limit=1
Authorization: Bearer <api_key>
```
- HTTP 200 → key is valid and has at least read access.
- HTTP 401 or 403 → "wrong key or missing permission" (Kurv was observed returning 403, not 401, for a bad key — treat both the same).
- HTTP 422 mentioning a plan/tier → "your Kurv plan does not allow this" (see plan tier gotcha above).
- Anything else → generic "Kurv returned an unexpected reply, try again."

## 3. Initiating a payment

**Base URLs:**
- Sandbox: `https://api-sandbox.kurv.app`
- Production: `https://api.kurv.app`

**Auth:** `Authorization: Bearer <api_key>` header on every call. Content type JSON (despite docs describing form-encoding — JSON is what the live API actually accepts and the only format confirmed working).

**Create a payment request:**

```
POST /payment-requests
Authorization: Bearer <api_key>
Content-Type: application/json

{
  "request_methods": ["WEB"],
  "amount": 12.34,
  "currency": "USD",
  "fixed_amount": true,
  "customer_first_name": "Jane Doe",
  "email": "jane@example.com",
  "reference_number": "ORDER-1042",
  "response_url": "https://merchant.example/kurv/callback?order=1042&token=<hmac>",
  "redirect_url": "https://merchant.example/order/1042/pay?kurv_return=1",
  "cancel_url": "https://merchant.example/order/1042/pay"
}
```

Field notes (confirmed against the live sandbox, not just docs):
- `amount` — a **JSON number in whole units with up to 2 decimal places** (e.g. `12.34`), never a string, never cents. Build it from integer minor units with exact integer math (`cents / 100` and `cents % 100`), never float division/`number_format`, to avoid rounding drift.
- `currency` — **must be upper case** (`"USD"`). Lower case (`"usd"`) gives a misleading 422 `"merchant does not have access to the specified currency"` that looks like a currency-support error but is actually just a casing bug.
- `customer_first_name` — the full name is enough; Kurv does not require a separate last name field for this call (it later derives a last name from the email on its own side for the lookup response).
- `fixed_amount: true` — keeps the hosted page from letting the buyer change the amount.
- `reference_number` — your own order reference. **Do not rely on this alone to identify the order later** — see section 5, rows with the same reference accumulate across retries and must be disambiguated by Kurv's own transaction id.
- `response_url` — the callback URL (see section 5). Must include whatever token/identifier you need to find the order again — Kurv's own transaction id does not exist yet at the time this call is made, so you cannot put it in the URL; use your own order id/UUID plus a signed token (HMAC) instead.
- `redirect_url` — where the buyer's browser lands after paying (or attempting to pay) on Kurv's page. Add your own marker query param (e.g. `?kurv_return=1`) so your return handler knows this is a post-Kurv return, distinct from someone just opening the pay page directly.
- `cancel_url` — where the buyer lands if they back out of Kurv's page without paying.
- A `429` response should be retried once after a short pause (e.g. 750ms) before giving up.
- Any 4xx/5xx/timeout/unreadable response → fail the checkout attempt; log the raw Kurv error server-side for diagnostics but never show it to the buyer (show a fixed generic message instead).

**Successful response:**

```json
{
  "result": "success",
  "transaction_id": "1074083OO",
  "short_url": "https://krpy.me/xxxxx",
  "long_url": "https://sandbox-pay.kurv.app/xxxxxxxxxxxxxxxx",
  "qrcode_link": "https://..."
}
```

Use `long_url` for the redirect (full hosted-page URL; `short_url` is a `krpy.me` short-link redirector to the same page — either works, `long_url` is simpler to validate). **Save `transaction_id`** — this is Kurv's own identifier for the payment request and is the only reliable key for matching status later. Treat the response as unusable unless `result === "success"` and both `transaction_id` and a `https://`-prefixed URL are present.

**Idempotency rule:** create exactly **one** payment request per order. If a payment request already exists for this order (saved URL/transaction_id present), **reuse the saved URL** and make no new Kurv call — do not create a second payment request on retry/reload. This was a real bug in the existing third-party plugin (see section 12) that led to double-charges, because every retry made a brand new link.

**Concurrency:** guard checkout-creation with a short-lived per-order lock so two near-simultaneous requests (e.g. double-click, two browser tabs) don't race into creating two payment requests.

**Rate limiting (recommended, mirrors what was built):** cap checkout-creation calls per order (e.g. 10/hour) and per IP (e.g. 30/hour); over the limit, refuse politely (HTTP 429 or WooCommerce equivalent) with a fixed "too many attempts" message and make no Kurv call.

## 4. Redirect flow

1. Buyer clicks "Pay now" on the merchant's checkout/pay page.
2. Merchant server creates (or reuses) the Kurv payment request as above.
3. Merchant redirects the buyer's browser (full page redirect, `window.location`, not an iframe — Kurv's hosted page sends `X-Frame-Options: sameorigin` and refuses to render inside an iframe) to the returned URL.
4. Buyer pays (or cancels) on Kurv's page.
5. Kurv redirects back to `redirect_url` (paid attempt) or `cancel_url` (explicit cancel). **Do not trust which URL Kurv used, or any query string Kurv appends to it, as proof of payment** — it is purely a UX convenience to decide which screen to show first; actual status always comes from the lookup in section 5.
6. On return, show a "we are confirming your payment, please don't pay again" waiting screen and start polling your own order-status endpoint (not Kurv's) — see section 7.

Kurv's hosted page cannot be styled, embedded, or have fields (ZIP/country) hidden by the merchant — this is a known limitation, not a bug to fix.

## 5. Payment status: the callback, and why it alone is not enough

**Callback URL:** `response_url` you supplied at creation time. Kurv POSTs to it with `Content-Type: application/json` and the result as the raw JSON body (not a form field, despite what Kurv's docs show).

Observed callback body keys:
```json
{
  "status": "...",
  "result": "ACK",
  "payment_id": "...",
  "transaction_id": "1074083OO",
  "reference_number": "ORDER-1042",
  "payment_type": "CC.DB",
  "currency": "USD",
  "amount": 12.34,
  "result_code": 100,
  "result_description": "...",
  "payment_frequency": null,
  "email": "jane@example.com",
  "mobile_no": null
}
```

**Because there is no signature, no secret, and no documented sender-IP allowlist on this callback, its body must never be read to decide anything.** The only thing that should be checked is: does the request carry a token that proves it's plausibly about *this* order? That token should be **your own invention**, not anything Kurv gives you:

- When building `response_url` at creation time, append your own order identifier and an HMAC token you compute yourself, e.g. `?order=<order-id-or-uuid>&token=<hmac-sha256(order-id, your-own-secret-key)>`.
- On callback receipt, recompute the HMAC from the `order` value and compare with `hash_equals()` (constant-time compare) against the `token` query param.
- A missing/wrong token, or an order that doesn't exist, or an order that belongs to a different configured Kurv account than the `{account}` segment in your callback route → log it and return 200 anyway, do nothing else.
- **A correct token does not mean the payment succeeded — it only means "go look this order up at Kurv's API now."** Queue exactly one lookup (ideally after the HTTP response has already been sent, so the callback responder stays fast) and let that lookup (section 5b) be the only thing that can write a "paid" status.
- Always answer the callback with HTTP 200 regardless of outcome (Kurv has no documented retry/backoff behavior for this product, so there's no benefit to a non-200, and returning 200 for "no-op" cases like an over-limit or unknown order avoids any possibility of Kurv treating this as an error to retry noisily).
- Rate-limit callback processing per order (e.g. one lookup trigger per 10 seconds) and per IP (e.g. 60/minute) to avoid a flood of forged/duplicate callbacks causing excessive API lookups — always still answer 200, just skip queuing the lookup when over the limit.
- Log the callback body's **key names only** (not full values) for diagnosis; never let it influence status.

### 5b. The authoritative lookup (this is what actually sets "paid")

```
GET /payment-requests/{transaction_id}
Authorization: Bearer <api_key>
```

Response shape:
```json
{
  "transaction": {
    "status": "success",
    "transaction_id": "1074083OO",
    "payment_id": "KP-ABC123",
    "amount": "12.34",
    "currency": "usd",
    "payment_type": "DB",
    "payment_date": "2026-11-05T18:30:00Z",
    "expiration_date": null,
    "status_description": null
  }
}
```

Observed `status` values: `pending` (not yet paid), `success` (paid, has `payment_id` and `payment_date`). No `expired`/`voided`/`failed` status has actually been observed from Kurv for this endpoint as of this writing — a request that was declined simply **stays `pending`** (see below); don't assume the full status enum documented anywhere is accurate, treat any unrecognized value as "unknown, do nothing, log it."

**Decision logic for marking an order paid — ALL of the following must hold:**
1. `transaction.status === "success"`
2. `transaction.transaction_id` equals the transaction id you saved when you created this payment request (never match on your own reference number alone — see below)
3. `transaction.amount` converted to minor units equals your order's amount in minor units, exactly
4. `transaction.currency` (lower-cased for comparison) equals your order's currency
5. `transaction.payment_type` indicates a sale, not a pre-auth or refund (`DB` or anything ending `.DB`, e.g. `CC.DB`)

If `payment_id` is missing from a `success` transaction (seen in practice), fall back to the history search (below) filtered to the same `transaction_id` to find the `payment_id`.

Only when all conditions hold: mark the order paid, record `payment_id`, record the paid timestamp (`payment_date` if present, else "now"). Use a guarded conditional update (only transition from pending/failed → paid) so two concurrent lookups can't double-process. Dispatch any "order paid" side effects (emails, fulfillment) only when your update actually changed a row (i.e. it wasn't already paid).

**A mismatch on amount/currency/type is a red flag — log it loudly, do not mark paid, and don't auto-retry.** This should essentially never happen unless something is wrong (wrong account, tampered data, Kurv-side bug).

**Why match on `transaction_id`, never on `reference_number` alone:** Kurv's history endpoint (below) returns old rows for a reused reference number (e.g. retries of the same WooCommerce order all share `wc-31`), so filtering by reference number alone will pick up stale unrelated rows. Always additionally filter to the saved `transaction_id`.

### 5c. History / decline detection

```
GET /payments?keywords=<reference_number>&limit=50
Authorization: Bearer <api_key>
```

Response: `{ "payments": [ { "transaction_id": ..., "payment_id": ..., "amount": ..., "currency": ..., "payment_type": ..., "status": "ACK"|"NOK", "status_label": "success"|"failed", "reference_number": ..., "payment_date": ..., "result_description": ... } ], "page": ..., "limit": ..., "page_count": ..., "total_count": ... }`. Max `limit` is 50 (higher gives 422). Also works as `GET /payments/{payment_id}` → `{ "payment": {...} }`.

**Important finding: a card decline does NOT change the payment-request's own status** — the request itself stays `pending` forever (or until actually paid). The *only* place a decline shows up is as a `status: "NOK"` row in this history endpoint, with `status_label: "failed"` and a human-readable reason in `result_description` (e.g. `"Card Declined (Do not honor)"`, `"Card Declined (Insufficient funds)"`, `"invalid postal code: N"`). `result_code` was empty on observed NOK rows (not a reliable numeric code to branch on).

**Practical consequence:** a declined card does not need to close/expire the payment link — the buyer can retry on the exact same hosted-page link, and a later attempt can succeed (observed: one transaction id had a NOK row followed later by a `success` state). So: on seeing a new NOK row (newer than the last decline you've already recorded for this order), surface a "your payment wasn't completed, you can try again" message and let the buyer re-click the *same* pay button (don't recreate the Kurv request).

### 5d. Backstop sweep

Because the callback can race the lookup (a callback has been observed arriving before `GET /payment-requests/{id}` even shows the request as anything but pending) and because the callback can simply never arrive (unsigned, no delivery guarantee documented), run a periodic background job that re-checks any order that is: still unpaid, has a saved Kurv transaction id, link is not already known-closed, is older than ~2 minutes (give the first callback/poll a chance first) and younger than some give-up window (e.g. 72 hours), and hasn't been checked in the last few minutes. This is what actually guarantees an order isn't stuck "pending" forever if the callback never shows up. Run it every ~10 minutes; make it read-only (never creates new Kurv requests); log a warning count of anything still stuck past your give-up window so a human can intervene.

### 5e. Second payment for an already-paid order

If a callback arrives for an order that's already marked paid, do a *single* history lookup (not the full-request lookup) filtered to the same `transaction_id`: if it finds a **different** `payment_id` than the one already recorded as paid, this is a genuine double-charge (seen in practice on the existing plugin — a retry created a second link, both got paid). Log it loudly for a human to refund manually; do not try to auto-refund.

## 6. Diagnostic logging

Record one row per lookup attempt (whether triggered by callback, poll, or sweep) containing at minimum: which order, what triggered it (callback/poll/sweep), outcome (paid / declined / still-pending / mismatch / error / unknown), Kurv's raw status string, Kurv's result code if any, a short human-readable reason, the Kurv transaction id, and the Kurv payment id if known. This is purely diagnostic (never itself decides status) but is invaluable for support — admins can see exactly what Kurv said about a stuck or disputed order instead of guessing.

## 7. Client-side flow (what the buyer's browser does)

1. **Pay page**: shows amount/currency (always read from your own order record server-side, never trust anything the browser sends for amount), a consent/terms checkbox if applicable, and a "Pay now" button.
2. Click → record consent server-side if required → call your own "create checkout" endpoint (server creates/reuses the Kurv payment request) → on success, `window.location.assign()` the returned Kurv URL. Validate the URL starts with `https://` before following it — never redirect to an untrusted scheme.
3. Buyer returns from Kurv with your marker query param present (e.g. `?kurv_return=1`). Strip the query string from the visible URL immediately (so a page refresh doesn't replay stale state), and enter a **"confirming your payment, please don't pay again"** waiting state.
4. Persist the "I am waiting" state (and when it started) in `sessionStorage` or similar, keyed by the order, so a page reload while waiting resumes the waiting state instead of showing "Pay now" again.
5. Poll a status endpoint on your own server every ~3 seconds *while the tab is visible* (pause polling when the tab is hidden, resume when visible again, to avoid hammering your server/Kurv from backgrounded tabs). That endpoint should, at most once every ~10 seconds per order, trigger the real lookup (section 5b) and then report back one of: `completed`, `waiting`, `retry` (a very recent decline — clear the waiting state and show "Pay now" again), or `unavailable` (order not payable anymore, e.g. not pending, or the Kurv account was deactivated).
6. `completed` → navigate to your order-confirmation/success page.
7. After some give-up period (e.g. 10 minutes of wall-clock waiting, not just visible time), stop polling and show a static "still confirming, you'll get a receipt by email" message with a manual "check again" link — the backstop sweep (5d) will still complete the order even if the buyer closes the tab.
8. Never show Kurv's own error text to the buyer — map every failure case to your own fixed, pre-written messages (see examples in section 8).

## 8. Error handling — fixed, non-leaky messages

Map every failure to a short fixed string shown to the buyer; never surface Kurv's raw error text or HTTP status:

| Situation | Buyer sees |
|---|---|
| Checkout creation currently locked (concurrent request) | "Your payment is being prepared. Please try again in a moment." |
| Order not payable (wrong state, inactive account, closed link) | "This payment link can no longer be used." |
| Rate limit hit | "Too many attempts. Please try again later." |
| Kurv API error/timeout on create | "We could not start your payment. Please try again." |
| Recent decline detected | "Your payment was not completed. You can try again." |

Raw Kurv error text, response bodies, and status codes go only to your server-side logs/admin-visible diagnostics (section 6), for support purposes.

## 9. Rate limiting summary

- Checkout/create-payment-request endpoint: cap per order (e.g. 10/hour) and per IP (e.g. 30/hour); reused/cached calls that don't hit Kurv still count against the limit.
- Status-poll endpoint: cap per IP (e.g. 60/minute); internally throttle the actual Kurv lookup to at most once every ~10 seconds per order regardless of how often the browser polls.
- Callback endpoint: cap per IP (e.g. 60/minute) and throttle the actual lookup-trigger to at most once every ~10 seconds per order; always still answer 200 even when throttled.

## 10. Known gaps / things to verify yourself before going live

These were open after sandbox-only testing and are not yet confirmed:
- Full, authoritative status/code enum for the lookup and history endpoints — only `pending`/`success` (lookup) and `ACK`/`NOK` (history) have actually been observed; no expired/voided/cancelled request has ever been seen, so "closed link" handling is a guess based on docs, not confirmed behavior.
- Whether a Kurv payment link can expire, and what happens when an already-paid link is opened again.
- Whether the same link can genuinely be paid twice (there's a real-world report of this happening — see section 12) and what, if anything, Kurv does to prevent it.
- What query parameters Kurv appends to your `redirect_url`/`cancel_url` on return (don't rely on any of them).
- Exact rate limits (429) for the create-payment-request endpoint — back off and retry once, but no documented limit numbers exist.
- No official sandbox decline test cards are documented; declines have been produced ad hoc. Amounts below 1.00 are not guaranteed to decline (that's a different gateway's sandbox behavior — don't assume it applies here without testing).
- Whether billing ZIP/country fields on Kurv's hosted page can be hidden or made optional — nothing in the docs suggests they can; budget for always collecting/showing them.
- Confirm PCI SAQ level (A) and the live-plan "Invoicing" tier requirement directly with Kurv support in writing before processing real payments.
- Kurv's product line also includes a separate "Gateway" / "Payment Enablement" product (different domain, different docs, signed webhooks, embedded card fields) which is a materially different integration (tokenize-then-charge, not redirect) — don't mix its docs/fields with the Merchant API hosted-page product described here.

## 11. Docs vs. reality — known discrepancies

Kurv's published docs (`docs.kurv.app`) differ from what the live sandbox API actually does. Build against the live API behavior described in this doc, not the docs:
- Docs describe the callback body as a form field named `response`; the live API POSTs a raw JSON body instead, no such form field exists.
- Docs show the lookup response as a `transactions` list; live API returns a single `transaction` object.
- Docs' expiry date format (`YYYY-MM-DD HH:MM`) is rejected by the live API in every format tried.
- Docs' sample response for a USD payment request shows a ZAR currency (apparent doc copy-paste error).
- An unknown/invalid `transaction_id` on the lookup endpoint returns HTTP 422 with message `"transaction_id is not valid"`, not HTTP 404.

## 12. Lessons from the existing third-party WooCommerce plugin (`Paysley/kurv-woocommerce`)

If extending or replacing this plugin, these are confirmed root causes of real production failures, worth checking are actually fixed:

1. **Wrong production base URL hardcoded** (`https://live.kurv.app`, which does not resolve) instead of `https://api.kurv.app`.
2. **Trusting the browser return instead of the API lookup.** The plugin's `response_url` and `redirect_url` pointed at the *same* handler, so the plain browser redirect and Kurv's server callback ran identical code, and the order was marked paid from the browser round-trip — never confirmed against `GET /payment-requests/{id}`. A buyer who closes the tab on Kurv's page before returning never gets their order marked paid even if they did pay.
3. **A new secret/link generated on every retry**, so Kurv's own transaction id was never saved, and old secrets stopped matching — breaking any later attempt to reconcile status.
4. **Duplicate hook registration** — the plugin's handler class got registered more than once, so every webhook/callback handler ran twice (risk: a refund action firing twice).
5. **Secret token logged in full inside a URL** written to logs.
6. **Empty billing email sent to Kurv** when the store's checkout didn't require one, producing a 422 ("email or mobile number is required") that looked like a generic failure.
7. **A naive phone-number country-code prefixer** turned an empty phone number into `"+1"`, which Kurv then rejected.
8. **No duplicate-payment detection**: a retry that created a second link and got paid twice was never flagged — the order was simply marked paid once, silently absorbing the extra charge with no record for staff to notice and refund.

Building a new plugin (or fixing this one) should start from: trust nothing from the browser or an unsigned callback, always confirm via the authoritative lookup (section 5b), save Kurv's transaction id at creation time and never regenerate it on retry, and flag (don't silently swallow) any evidence of a double payment.

## 13. Suggested WordPress/WooCommerce-side configuration screen

A settings screen per Kurv-connected store (or per payment gateway instance, if supporting multiple Kurv accounts) should expose:
- Account label
- Environment toggle (sandbox/production) with an inline note that the key prefix must match
- API key field (masked, write-only — never echo the stored value back, show only "a key is saved" once set)
- "Test connection" button (calls section 2's cheap read-only ping, reports plain-word results)
- Active/inactive toggle
- Reference prefix (optional, cosmetic)

No currency selector is needed if the store/gateway is effectively single-currency per Kurv account; otherwise reject/disable currencies Kurv hasn't confirmed support for until tested (GBP support is unconfirmed as of this writing — USD is the only currency actually exercised in testing).
