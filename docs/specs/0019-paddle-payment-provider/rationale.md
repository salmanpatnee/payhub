# 0019 Rationale: Paddle as the thirteenth payment provider

## Context

> ⚠️ Premise note: Paddle is a Merchant of Record (the company that legally sells to the customer) built for software sellers. Its Acceptable Use Policy (updated 2026-04-13) lists advertising and marketing services, human services such as consulting and design, reselling, and taking payments for other brands as prohibited. PayHub is an agency taking payments for several brands, so Paddle may refuse a live account or close it later, and the build could end up unused. The engineer chose to design it in full anyway, and sandbox work does not need Paddle's approval. The spec therefore treats written approval from Paddle as a gate for a live key (see `index.md`, Follow-up), not as something the code enforces.

PayHub runs twelve parallel providers behind one `PaymentProvider` enum, and the project rules fix how a new one must behave: status comes from a signed webhook (or a clearly scoped read only exception), the amount is always read from the server side `Payment` record, every client is per account, secrets are encrypted per account, and every payment surface (forms, CSV, dashboard, receipts) must cover every provider.

The engineer wants to add Paddle (Paddle Billing, the current API). Research in `docs/research/paddle.md` (2026-12-11) and sandbox runs found: Paddle bills in about 30 currencies including USD and GBP (PKR is not supported and is not needed); a transaction can be created from a custom price on an existing product; a default payment link must be set on the account even in the sandbox; payment status arrives in a signed webhook with an event id (`Paddle-Signature`, HMAC SHA256 of `ts:rawBody`); there is no idempotency header in the docs read; and Paddle adds sales tax and VAT unless the price is set tax inclusive. Sandbox runs also showed that one product backs both a USD and a GBP transaction, that `tax_mode` internal keeps the total equal to the sent amount, and that the minimum payment is 70 cents or 55 pence.

Not deciding means no Paddle option exists for brands that need a Merchant of Record or want a card form that handles tax for them.

## Options considered

### Option 1: Inline checkout on PayHub's pay page, webhook only

PayHub creates one Paddle transaction per payment from the `Payment` amount, then mounts Paddle's inline frame on its own pay page after consent. The client pays inside PayHub's layout. Only the signed `transaction.completed` completes the payment.

**Pros**:
- Keeps PayHub's brand page, consent gate and amount display; no redirect.
- Fits the "webhook only" rule with no scoped exception, like Whop and Dodo.
- The default payment link Paddle demands can be a tiny PayHub route, so it is a real, working page.

**Cons**:
- Adds a third party script and frame to the pay page, so the CSP host list must be exactly right and cannot be known until a staging run.
- No Apple Pay (the Apple Pay domain file belongs to Square).
- If the client's session breaks mid payment, a retry on the same transaction may not be possible (open question).

### Option 2: Paddle's overlay popup

Same server side flow, but Paddle.js opens its checkout in a popup over the pay page.

**Pros**:
- Less layout work and a smaller visible integration.

**Cons**:
- Popup blockers and mobile browsers make it less reliable.
- PayHub gets less control of the page and the waiting state.

### Option 3: Redirect to Paddle's `checkout.url`

Send the client to the URL Paddle returns with the transaction.

**Pros**:
- Looks like the Kurv and Worldpay redirect flow.

**Cons**:
- That URL is the account's default payment link plus `?_ptxn=`, so it is still a page that must load Paddle.js. It is not a Paddle hosted page, so it gives none of the usual benefit of a redirect.

### Option 4: Read only lookup fallback in addition to the webhook

Option 1 plus a sweep that reads `GET /transactions/{id}` for stale `pending` payments, the way MPGS and NMI work.

**Pros**:
- Recovers a payment whose webhook was lost, without an admin.

**Cons**:
- Adds a sweep, a resolver and an attempts table, and breaks the clean "webhook only" status of this provider. Paddle already retries about 60 times over 2 days and an admin can replay a notification.

## Rationale

Option 1 is chosen because it matches how the project already treats a Merchant of Record with a payment frame (Dodo embed and Whop embed): the client stays on PayHub's page, and status comes from a signed webhook with an event id, which Paddle provides. The forces from Context point the same way: the rule that status never comes from the browser, the per account client rule, and Paddle's own requirement for a default payment link, which becomes a small redirect route here instead of a dead setting. Option 3 buys nothing because Paddle's "redirect" is not hosted. Option 2 trades control for a little less layout work and is worse on mobile.

Option 4 was left out on purpose. The engineer picked webhook only. Paddle's retry window is long, dedupe on `event_id` makes a replay safe, and every extra status writer on the money path is something that can be wrong. A lookup can be added later by a new spec if lost webhooks show up in practice.

Product and price: one Paddle product per account with an inline custom price per payment (Option A of the product question) was chosen over one product per currency or a product per payment. The sandbox showed the product has no currency, so one id serves both USD and GBP, and creating a product per payment would fill Paddle's catalog and add a failure point. The price is sent tax inclusive so the client pays exactly the PayHub amount and the exact amount match stays meaningful.

RECOMMEND items settled here: cancel, delete and expiry first cancel the Paddle transaction through the API and fail closed (the cross check pointed out that a time window would leave the transaction payable forever; runner up: a 24 hour lock window, simpler to build but late successes stay possible); the webhook job runs synchronously and returns 500 on failure (as Dodo, because Paddle needs a 200 inside 5 seconds and retries otherwise); discounts and tax id entry are switched off in the frame so the total cannot move; customer details are passed to Paddle.js on open and no Paddle customer or address objects are created (fewer calls, no duplicate customers); the PHP SDK was the engineer's choice over `Http`, with a build step that falls back to `Http` if the SDK cannot do the three calls (runner up: `Http` from the start, as Dodo's spec did); and PayHub sends no payment method list so the Paddle account's dashboard settings decide.

## References

None. The engineer chose no references; the source for the Paddle facts is `docs/research/paddle.md` and the sandbox runs on 2026-12-11.

## Evidence: sandbox runs (2026-12-11)

- USD 30.00 and GBP 30.00 draft transactions created from the same existing product with an inline custom price: both `draft`, totals `3000`, each with `checkout.url` equal to the default payment link plus `?_ptxn=txn_...`.
- Tax inclusive (`tax_mode` internal): total `3000`, tax `0`, subtotal `3000` for USD 30.00 (no address given, so no tax shown; the non US check is an open question).
- Minimum payment: USD 0.50 refused with "Minimum payment amount: 70"; GBP 0.30 refused with "Minimum payment amount: 55" (error `transaction_balance_less_than_charge_limit`).
- Earlier run: creating a transaction without a default payment link fails with `transaction_default_checkout_url_not_set`; passing `checkout.url` does not bypass it.
- Not yet run: paying with a test card, GBP payment end to end, the `transaction.completed` payload, the retried webhook timestamp, the CSP hosts.
