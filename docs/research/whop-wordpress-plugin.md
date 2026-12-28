# Whop — technical reference for a WordPress/WooCommerce gateway plugin

Extracted from a working server-side Whop Checkout integration. This describes the Whop
mechanics only — no framework-specific code — so it can be reimplemented as a plain PHP
WordPress/WooCommerce payment gateway.

## 1. Overview

Whop is used here as a **hosted/embedded checkout provider**, not a card-tokenizing gateway.
The merchant's server never sees card data. Instead, for every order the server asks Whop's
API to create a one-off, hidden "checkout configuration" priced at the order's exact amount,
then either:

- **embed mode** — mounts Whop's JS checkout widget directly inside the merchant's own
  checkout page, or
- **redirect mode** — sends the buyer's browser to Whop's own hosted checkout URL.

The order is marked paid **only** when a signed webhook (`payment.succeeded`) arrives from
Whop. Nothing the browser reports (an `onComplete` callback, a return-URL query string) is
ever trusted to change order status. There is no status lookup/poll-the-API fallback — webhook
or nothing, by design.

## 2. Merchant account configuration

Per connected Whop account/company, store:

| Field | Secret? | Source |
|---|---|---|
| `company_id` (Whop calls this `account_id` in the checkout-create call; starts `biz_`) | no | Whop dashboard |
| `api_key` | **yes** — encrypt at rest, never mass-assign from raw input, never return to browser/admin UI after save (show only a boolean "is a key set") | Whop dashboard → API keys, needs `checkout_configuration:create`, `plan:create`/update, and a webhook-create permission |
| `webhook_secret` (the `ws_` signing secret) | **yes** — encrypt at rest | returned once by Whop when you create the webhook (see §9); not re-fetchable, so store it immediately |
| `environment` | no | `sandbox` or `production` — picks which Whop API/checkout host to use |
| `checkout_mode` | no | `embed` (default) or `redirect` — admin choice per account |
| `is_active` | no | admin toggle |

Only one **active** account should be allowed per `company_id` (reject activating a second
active account against the same company).

A "Test connection" action should make one cheap **read-only** call with the typed-in key
before saving, and map the HTTP status to plain words:
- 2xx → ok
- 401 → "wrong API key"
- 403 → "key lacks permission"
- 404 → "wrong company ID"
- anything else → generic "unexpected reply, try again"

Call used for this: `GET /companies/{company_id}` against the API base URL (see §10 for hosts).

## 3. Creating a checkout (per order, once)

Endpoint: `POST /checkout_configurations`

Auth: `Authorization: Bearer {api_key}`, `Accept: application/json`, `Content-Type: application/json`.

**Request body** (confirmed against the live sandbox API — note the *older* inline `plan`
shape is rejected with "variant_id is required for payment mode"; this is the shape that works):

```json
{
  "mode": "payment",
  "account_id": "biz_xxxxxxxx",
  "variant": {
    "title": "Order #1234",
    "description": "Order #1234",
    "billing_type": "one_time",
    "release_method": "buy_now",
    "visibility": "hidden",
    "currency": "usd",
    "initial_price": 111.00,
    "adaptive_pricing_enabled": false
  },
  "metadata": {
    "order_id": "ord_uuid-or-reference",
    "reference": "human readable reference"
  },
  "redirect_url": "https://merchant-site.example/checkout/order/1234"
}
```

Field notes:
- `currency` — **lowercase** (`"usd"`, `"gbp"`), not uppercase.
- `initial_price` — a **JSON number in major units** (dollars, not cents) built from integer
  cent math, e.g. cents 11100 → `111.00`. Never pass a float straight from a form; derive it
  deterministically from the integer minor-unit amount stored for the order.
- `visibility: "hidden"` — keeps this one-off price out of the company's public store/catalog.
- `adaptive_pricing_enabled: false` — **required**, otherwise Whop will show the buyer a
  converted local-currency price (observed: a USD order showing PKR in the embed). Always
  charge in the order's own currency.
- Do **not** send `payment_method_configuration`. Which payment methods appear (cards, Apple
  Pay, Google Pay, PayPal) is controlled entirely by the Whop account's own dashboard setting
  (Settings → Checkout), not by this call.
- `metadata` — put your own order identifier here. This is the *only* way to match the later
  webhook back to your order (see §5). Keep it to simple string values.
- `redirect_url` — must be `https://`; where Whop sends the browser back to (used by redirect
  mode, and by embed mode's `returnUrl` option, see §4).
- Not pinned to a specific `Api-Version-Date` header in the working implementation (no
  confirmed value); a captured real webhook envelope had `api_version_date: "2026-11-02-1"`,
  which a future build could pin to for stability.

**Response** (shape actually used):

```json
{
  "id": "ch_xxxxxxxxxxxx",
  "purchase_url": "https://sandbox.whop.com/checkout/ch_xxxxxxxxxxxx/"
}
```

`purchase_url` may come back as a bare path (e.g. `/checkout/ch_xxx/`) rather than a full URL
— if it doesn't already start with `https://`, prepend the environment's checkout host (see
§10). Validate the `id` starts with `ch_` and the path is non-empty before trusting the reply;
treat anything else as an unreadable/failed response.

**Create-once, reuse forever**: store `id` (checkout configuration id) and the resolved full
`purchase_url` against the order the first time this call succeeds. Every subsequent request
for that order (page reload, retry click, a second browser tab) must **reuse the stored
values and make no further Whop call** — never create two checkout configurations for the
same order. Guard this with:
- a short-lived lock keyed by the order id (e.g. 60s), so two near-simultaneous requests don't
  race to create two configurations — a request that can't acquire the lock within ~5s should
  fail with a "busy, try again shortly" response rather than silently retrying;
- a has-checkout check at the top of the handler that, if already set, just returns the saved
  values immediately without touching Whop at all.

Once a checkout configuration has been created for an order, treat the order's **amount,
currency, provider account, and brand/store as locked** — do not allow them to be edited, and
do not allow the order to be cancelled/deleted, because the Whop checkout is still open and
payable independent of your own app's state. Deleting the order server-side does not close the
Whop checkout.

**Failure handling**: a Whop 5xx, a connection timeout, or an unreadable reply should be
treated as a hard failure (HTTP 502 to your own client), and nothing should be saved — no
partial state, so the next attempt tries again cleanly. Recommended HTTP client timeouts:
~10s to connect, ~30s total. Log the raw Whop error server-side for operators only; never
surface Whop's own error text to the buyer (see §7).

**Rate limiting** (values used in the reference implementation, tune to taste): 10 checkout
calls per order per hour, 30 per IP per hour; reuse calls (hitting the already-has-checkout
path) still count toward the cap. First limit hit → HTTP 429, no Whop call made.

## 4. Checkout modes

### Embed

Uses Whop's **`@whop/elements`** JS package (npm). Flow:

```js
import { loadWhop } from '@whop/elements'

const Whop = await loadWhop()                      // loads the SDK
const whop = Whop({ environment })                  // 'sandbox' | 'production'

// Two layers: a "group" holding session options, then its mountable "checkout" element.
const group = whop.checkout.create({
  checkoutConfiguration: 'ch_xxxxxxxxxxxx',         // the id from §3
  returnUrl: 'https://merchant-site.example/checkout/order/1234',
  appearance: {
    classes: {
      'whop-CheckoutSummary': { display: 'none' },  // hide Whop's own seller/price summary
      'whop-Email': { display: 'none' },             // hide Whop's email field (you prefill it)
    },
  },
  onComplete: () => { /* display only — do NOT mark the order paid here */ },
})

const checkoutElement = group.create('checkout', {
  buyerEmail: order.customerEmail,      // prefill + lock the email field
  lockBuyerEmail: true,
  defaultValues: {
    billingDetails: { name: order.customerName },  // prefill billing name
  },
})

checkoutElement.mount(containerElement)   // mount into a DOM node on your checkout page
```

Notes:
- `buyerEmail` / `lockBuyerEmail` and `defaultValues.billingDetails.name` go on the **element**
  options (the second `create()` call), not the group options.
- Billing address/country fields **cannot** be hidden — Whop blocks payment with "Complete
  your billing details before continuing" if you try. Only the summary and email rows can be
  hidden via the `appearance.classes` trick above (undocumented by Whop; could regress on a
  Whop-side update).
- Hiding elements with CSS class toggles via `appearance.classes` is a workaround, not an
  official API — re-verify after any `@whop/elements` upgrade.
- `onComplete` fires in the browser and is **display-only**. It must never be used to mark an
  order paid — only drive a "now show the confirming/waiting UI" transition from it.
- To destroy/unmount, call `.destroy()` on the group object (exists as an optional method;
  guard the call defensively since it may already be gone).
- Mount timing: wait one tick (e.g. a `setTimeout(…, 0)`/`requestAnimationFrame`) after setting
  the container visible so the DOM node exists before `.mount()` is called.

### Redirect

Simpler: once you have `purchase_url` from §3, send the browser there (full-page redirect,
`window.location.assign(purchase_url)` or an HTTP redirect). No JS SDK needed. The buyer pays
on Whop's own hosted page and is sent back to `redirect_url` afterward.

**Mode precedence**: always use whatever mode the *checkout-create response* says the account
is currently in, not whatever the page loaded with — an admin may have flipped the account's
mode in between page load and the buyer clicking Pay.

## 5. Payment status / webhooks

**This is the only source of truth for "did the buyer pay."**

Webhook endpoint you must expose: one route per connected account, e.g.
`POST /webhook/whop/{accountId}` (exclude it from any CSRF middleware, and read the **raw**
request body — do not let anything parse/re-encode it before signature verification).

### Registering the webhook

`POST /webhooks` against the Whop API (same auth as §3):

```json
{ "url": "https://merchant-site.example/webhook/whop/1", "events": ["payment.succeeded", "payment.failed"] }
```

Response includes an `id` and a signing secret (looked for under `webhook_secret` or `secret`
key in the reply — Whop's docs are not fully consistent on the field name, check both).
**This secret is shown once** — store it encrypted immediately. There is a confirm-before
step needed if an account already has a secret, since re-registering replaces it.

### Verifying a delivery (Standard Webhooks spec)

Whop signs deliveries the "Standard Webhooks" way. Headers on every POST:

- `webhook-id`
- `webhook-timestamp` (unix seconds, as a string)
- `webhook-signature` — may contain **multiple space-separated** `v1,<base64>` values; any one
  matching is a pass.

Verification:

```
signed_content = "{webhook-id}.{webhook-timestamp}.{raw_request_body}"
expected = base64_encode( HMAC_SHA256(signed_content, secret) )
```

Reject (401, do not process) if:
- the timestamp is not purely numeric, or
- `abs(now() - timestamp) > 300` seconds (5-minute replay tolerance), or
- no `v1,` value in the header matches `expected` via a constant-time compare.

Reject with 403 (not 401) if the account simply has no webhook secret stored yet — i.e. it was
never registered.

**Secret format gotcha**: try both the secret exactly as stored, *and* the secret with a
`ws_`/`whsec_` prefix stripped then base64-decoded, as the HMAC key — accept whichever
produces a match. (Whop's documentation was ambiguous on whether the stored secret is used
raw or needs prefix-stripping + decoding first; trying both is the safe approach and doesn't
weaken security since both derive from the same secret.)

**Replay behavior confirmed in testing**: manually replaying an 11-minute-old delivery from
Whop's own dashboard ("Replay delivery") came back with a **freshly generated**
`webhook-timestamp` — i.e. Whop re-signs replays/retries with the current time, so the
5-minute window does not reject legitimate retries. Automatic retry-after-failure was not
separately exercised but is expected to behave the same way.

### Idempotency

Keep a table of processed webhook ids: `webhook_id` (unique), `event_type`, timestamp. Before
acting on a delivery, attempt an insert-or-ignore of its `webhook-id`; if the row already
existed (0 rows inserted), skip processing — this is a duplicate delivery. Do this insert
**inside the same database transaction** as the order-status update, so that if the job fails
partway through, the transaction (and the dedupe row) rolls back together and Whop's retry is
correctly reprocessed rather than silently dropped.

### Which events matter

- `payment.succeeded` — the **only** event that may ever mark an order paid.
- `payment.failed` — log only, never changes order status (the buyer may retry inside Whop's
  own checkout and still succeed afterward).
- Everything else (refunds, disputes, …) — acknowledge with 200 after dedupe, log at info
  level, no status change. This integration does not track Whop-side refunds/disputes at all;
  those stay managed in the Whop dashboard.

### Reading the `payment.succeeded` body

The event envelope (from a captured real webhook):

```json
{
  "id": "msg_...",
  "type": "payment.succeeded",
  "timestamp": "...",
  "api_version": "v1",
  "api_version_date": "2026-11-02-1",
  "data": { "...": "the payment object, see below" }
}
```

Event type is at `type` (fall back to `event` if absent — defensive, not confirmed necessary).

The payment object (`data`) has **money fields as objects, not plain numbers**:

```json
{
  "id": "pay_xxxx",
  "subtotal":   { "currency": "usd", "amount": "100.00", "decimals": 2 },
  "total":      { "currency": "usd", "amount": "100.00", "decimals": 2 },
  "tax_amount": { "currency": "usd", "amount": "0.00",   "decimals": 2 },
  "usd_total":  { "currency": "usd", "amount": "100.00", "decimals": 2 },
  "currency": "usd",
  "paid_at": "2026-11-03T12:00:00Z",
  "status": "paid",
  "substatus": "succeeded",
  "metadata": { "order_id": "...", "reference": "..." },
  "payment_method_type": "card",
  "customer_email": "...",
  "billing_address": { "name": "..." }
}
```

**Critical gotcha**: a naive integration reading `data.subtotal` as a plain number will break
on every event — `subtotal` (and `total`, `tax_amount`, `usd_total`) are **objects**
`{currency, amount: "<decimal string>", decimals}`. Always check `is_array($value)` and pull
`['amount']` out of it before parsing. Accept the raw field being a plain number/string too,
defensively, but expect the object shape in production.

**Which money field equals what you charged**: use `subtotal` — confirmed by matching a known
$100 order against the real webhook body (where `subtotal`/`total`/`usd_total` all equalled
`100.00` with zero tax). If Whop ever adds tax/fees on top for some accounts, `subtotal` is
the field that should still equal your original `initial_price`, so verify against that one,
not `total`.

**Currency**: top-level `currency` field, lowercase. Fall back to the currency embedded inside
the money object if the top-level field is missing.

### Matching the event to your order

`data.metadata.order_id` (whatever key you put in §3's `metadata`) is the only link back to
your order. If it's missing, log and ignore (could be a payment made directly from the Whop
dashboard, unrelated to your checkout flow) — never guess.

### Marking the order paid — full guard checklist

Before setting status to paid, verify **all** of:
1. the order exists (lookup by your own id from `metadata`),
2. the order's provider/account matches the account the webhook arrived on (route's account id
   == order's stored account id) — a success for the wrong account is an error-level log, no
   change,
3. `subtotal` amount (converted to integer minor units) exactly equals the order's stored
   amount, **and** currency matches exactly — any mismatch is an error-level log, no change,
4. the order isn't already `cancelled` (success for a cancelled order → error-level log, no
   change),
5. the order isn't already `completed` — if it is, and the incoming Whop payment id differs
   from what's already recorded, log an error (a second distinct successful payment against
   an already-paid order — staff should refund the extra one manually in the Whop dashboard);
   otherwise just no-op.

Then perform the status update as a single guarded `UPDATE … WHERE status IN ('pending',
'failed')` (or your equivalent optimistic check) so that only one delivery can ever be the one
that flips status — a concurrent duplicate naturally no-ops. Record the Whop payment id and
paid-at timestamp from the event (fall back to "now" if `paid_at` is unparseable).

**No lookup/poll fallback exists in this design.** If a webhook is lost entirely, the order
stays pending until Whop's own retry schedule delivers it (observed: Whop retries roughly a
dozen times over ~71 hours) or an operator manually checks the Whop dashboard. A future
version could add a periodic reconciliation lookup against Whop's payments API if lost
webhooks become a real problem; the current design deliberately omits one to keep "status
comes from webhooks only" with no exception.

## 6. Client-side flow (what the buyer sees)

1. Consent/terms checkbox (if your checkout requires one) must be recorded **before** the
   checkout-create call fires — enforce this server-side too, not just by disabling the button.
2. Buyer clicks Pay (redirect mode) or the widget auto-mounts on page load (embed mode).
3. Call your own checkout-create endpoint (§3). On success:
   - embed → mount the widget (§4);
   - redirect → navigate to `purchase_url`.
4. After the buyer finishes paying (embed's `onComplete`, or returning from the redirect with
   a `status`/`payment` query string Whop appends), show a **"confirming your payment, please
   don't pay again"** state and start polling your own backend's order-status endpoint (e.g.
   every 3 seconds) — never Whop directly, never trust the return query string's value for
   anything beyond "show a waiting spinner."
5. Strip the `status`/`payment` query parameters from the URL on load (cosmetic/security —
   don't let the URL look authoritative) but **remember the "I am waiting" state in
   `sessionStorage`** keyed by order id, because the query string is gone on reload. On reload,
   if that stored state exists, resume the waiting/polling UI immediately rather than showing
   "Pay now" again.
6. Give up polling after a fixed window of *visible* tab time (e.g. 10 minutes — don't count
   time the tab was backgrounded) and show a static "still confirming, you'll get a receipt by
   email" message with no further polling; the webhook can still complete the order later.
7. A return with a failed/canceled status should let the buyer retry (show the checkout again,
   don't lock them out).
8. Never show Whop's own raw error text to the buyer — use a small fixed set of your own
   messages for the handful of failure cases (busy/locked, link no longer usable, too many
   attempts, couldn't start payment). Whop's *own* checkout UI (embedded or hosted) shows its
   own card-decline errors inside its own box/page — that part is outside your control and
   fine to leave as-is.
9. Keep the checkout container out of any session-replay/analytics recording (card entry
   happens inside Whop's iframe, but still worth isolating the container defensively).

## 7. Error responses from your own checkout-create endpoint

| Trigger | Status | Buyer-facing message |
|---|---|---|
| Lock busy (another request already creating a configuration) | 409 | "Your payment is being prepared, try again in a moment" |
| Order not payable (wrong status, inactive account, no consent) | 422 | "This payment link can no longer be used" |
| Rate limit hit | 429 | "Too many attempts, try again later" |
| Whop 5xx / timeout / unreadable reply | 502 | "We could not start your payment, please try again" |

Only 409 and 502 should offer a retry button; 422 and 429 should not (link dead / cool down).

## 8. Locking & immutability

Once a checkout configuration exists for an order (i.e. the moment §3's create call first
succeeds), treat as **permanently locked**: amount, currency, provider account, and
store/brand. Also block order cancellation/deletion while a configuration exists — Whop's
checkout stays open and payable regardless of what your app does locally, so deleting the
local order would desync from reality. Unused/abandoned configurations (buyer never finishes)
simply accumulate in Whop with no cleanup call known — accept this unless it becomes noisy
enough to warrant archiving via API (not confirmed whether Whop supports archiving a
configuration).

## 9. CSP / allowed hosts (only needed in embed mode)

If your checkout page has a Content-Security-Policy, and the account is in embed mode, allow:

- **script-src / frame-src**: `https://cdn.whop.com` (the `@whop/elements` CDN host used for
  both script loading and the card-entry iframe)
- **connect-src**: the API host for the account's environment (sandbox:
  `https://sandbox-api.whop.com`, production: `https://api.whop.com`)

If the embed's payment methods (Apple Pay, Google Pay, PayPal, ACH/Plaid) are enabled on the
Whop account, additional third-party hosts load inside the embed and need allowlisting too —
pull the exact list from `@whop/elements`' own `contentSecurityPolicy()` helper (it ships one)
rather than hand-maintaining it; it covers things like `pay.google.com`,
`applepay.cdn-apple.com`, `js.braintreegateway.com`, `www.paypal.com`, `cdn.plaid.com`, and
their sandbox variants, across script/frame/connect/font directives.

**Redirect mode needs none of the above** — the buyer leaves your page entirely, so no Whop
host needs to be in your own CSP.

Never add `unsafe-inline` or `unsafe-eval` for this integration — it isn't needed.

## 10. Hosts by environment

| | sandbox | production |
|---|---|---|
| API base | `https://sandbox-api.whop.com/api/v1` | `https://api.whop.com/api/v1` |
| Connect (CSP) | `https://sandbox-api.whop.com` | `https://api.whop.com` |
| Checkout page host (prefix for a bare `purchase_url` path) | `https://sandbox.whop.com` | `https://whop.com` |
| Embed script/frame CDN | `https://cdn.whop.com` | `https://cdn.whop.com` (same for both) |

The checkout-page hosts above were confirmed working against the sandbox; the production host
is inferred by symmetry (`sandbox.whop.com` → `whop.com`) and should be double-checked against
a real production `purchase_url` reply before relying on it.

## 11. Known gaps / things to verify before relying on this in production

- No confirmation whether Whop allows archiving/disabling a checkout configuration by API
  (would let you close a cancelled order's Whop checkout instead of just blocking cancellation
  locally).
- Whether a configuration can be paid more than once, or limited to a single use ("stock of
  1") — not confirmed.
- Whether a brand/store rename needs to propagate anywhere on the Whop side — not applicable
  here since no Whop "product" object is created per brand (the working shape uses a fully
  inline, hidden `variant` with no persistent product).
- No `Api-Version-Date` pinning currently in use; consider pinning once a stable value is
  confirmed, to avoid breakage from Whop API changes.
- PCI scope: since embed mode runs Whop's card iframe *inside* your own page, confirm SAQ A vs
  SAQ A-EP with your acquirer/QSA before going live with embed mode — redirect mode is the
  unambiguously lighter PCI case (buyer fully leaves your page).
- Whop acts as **merchant of record** for payments made this way — it settles to the connected
  company and can hold/suspend payouts independently of your app. This is a business/financial
  risk to flag to the merchant, not something code can mitigate.
- Fees observed: roughly 2.7% + $0.30 domestic, higher for international cards/currency
  conversion — confirm current pricing with Whop before launch.
- Payments made this way do **not** appear as normal storefront "invoices" in the Whop
  dashboard (expected, since the plan/variant is deliberately hidden) — just as individual
  payment records.
