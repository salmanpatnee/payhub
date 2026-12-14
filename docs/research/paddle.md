# Paddle (Paddle Billing) research

Researched 2026-12-11. Sources read (via fetch): developer.paddle.com landing, `llms.txt`, `llms/api-reference.txt`, `api-reference/about/authentication.md`, `sdks/sandbox.md`, `webhooks/about/how-webhooks-work.md`, `webhooks/about/signature-verification.md`, `build/transactions/create-transaction.md`, `build/transactions/create-transaction-adjustments.md`, `build/transactions/bill-create-custom-items-prices-products.md`, `build/transactions/pass-transaction-checkout.md`, `build/checkout/build-overlay-checkout.md`, `concepts/sell/supported-currencies.md`, `api-reference/currencies/list-currencies.md`, `paddle-js/about/include-paddlejs.md`, `sdks/ai/paddle-mcp.md`, `sdks/ai/docs-mcp.md`, `sdks/ai/agent-skills.md`, https://paddle.com/support/aup/ (updated 2026-04-13), https://www.paddle.com/legal/terms, https://www.paddle.com/pricing. Not found (404): card payment method page, idempotency page, hosted-checkout-mobile-apps page. Not read: account verification, go-live checklist, Apple Pay and Google Pay pages, error codes. Part of the MSA text was cut off; what it says about acting for the product owner and subcontracting comes from a summary, not the full text. No sandbox keys were available, so nothing was run.

## Verdict

Not feasible for PayHub as it is used today. Paddle is a Merchant of Record for software sellers. Its Acceptable Use Policy bars advertising or marketing services, human services such as consulting, reselling, and taking payments on behalf of other brands. PayHub is an agency taking payments for several brands. Technically it would fit the "signed webhook only" rule. The blocker is the policy, not the API.

## What Paddle is

- Merchant of Record: Paddle is the seller, handles tax, invoices, refunds and chargebacks, and pays the merchant out.
- Aimed at SaaS and digital products. Products and prices are a catalog, though one-off non-catalog items are allowed.
- Currencies: about 30 payment currencies (USD, GBP, EUR and more). **PKR is not supported.** Pakistani buyers are charged in USD.

## API summary

- Auth: `Authorization: Bearer <api key>`. Keys `pdl_sdbx_apikey_...` (sandbox) and `pdl_live_apikey_...` (live). Server side only. Default expiry 90 days, max 1 year. Paddle.js uses a separate client token.
- Hosts: live `https://api.paddle.com`, sandbox `https://sandbox-api.paddle.com`. Sandbox is a separate account (sandbox-vendors.paddle.com) with no shared data or keys.
- Create payment: `POST /transactions` with `items` (a catalog `price_id`, or inline `price` with `unit_price` for a custom amount). Without `customer_id` and `address_id` it is `draft`; with both, `ready`.
- Response: includes `checkout.url` (default payment link plus `?_ptxn=txn_...`). The payment page must load Paddle.js. The default payment link must be set and approved on live; sandbox accepts any domain.
- Amounts: strings in minor units (`"3000"` = 30.00 USD). Decimals per currency from `GET /currencies`.
- Statuses: draft, ready, billed, paid, completed, past_due, canceled. `paid` is interim, `completed` is final.
- Errors and rate limits: not read.

## Status source

- Webhook: yes. Header `Paddle-Signature: ts=<unix>;h1=<hex>`. HMAC-SHA256 of `ts:rawBody` with the destination's endpoint secret. Envelope has `event_id` (`evt_`), `event_type`, `occurred_at`, `notification_id`. At least once delivery, answer 200 within 5 seconds, dedupe on `event_id`. Live retries about 60 times over 2 days; sandbox 3 times over 2 minutes.
- Events: `transaction.paid`, `transaction.completed`, `transaction.payment_failed`, `transaction.canceled`, `adjustment.created` / `adjustment.updated`, and more.
- Lookup: yes, `GET /transactions/{id}`.
- PayHub rule: webhooks only (Stripe and Whop style). Signed, has an event id, so no scoped exception is needed.

## Fit with PayHub rules

| Area | Paddle | Note |
|---|---|---|
| Checkout | Paddle.js overlay or inline, or `checkout.url` page that loads Paddle.js | Would need PayHub's own page or domain approved as the default payment link |
| Credentials | API key, client token, webhook secret per account | Fits per-account client; encrypt key and secret |
| Status source | Signed webhook | Fits |
| Dedupe / double charge | `event_id` dedupe. **No idempotency key found** in the docs read | Guard with one transaction per payment (store the txn id) |
| Amount | Minor units as strings | Fits integer cents |
| Currency | USD, GBP yes; **PKR no** | |
| Test cards and declines | 4242 4242 4242 4242 (no 3DS), 4000 0038 0000 0446 (3DS), 4000 0000 0000 0002 (declined), 4000 0027 6000 3184 (works first, later declines), 4000 0566 5566 5556 (Visa debit). Any future expiry | Other decline triggers not found |
| PCI | Not checked. Paddle-hosted fields suggest SAQ A (my inference) | Confirm |
| CSP hosts | Script host `https://cdn.paddle.com/paddle/v2/paddle.js`. Frame and connect hosts not documented | Check on sandbox with the browser console |
| Refund / capture | `POST /adjustments` (refund, full or partial). Live refunds may need approval (auto-approved up to about 400 USD for verified accounts). Chargebacks create adjustments | Refunds go through Paddle, not PayHub |

## Real tests

Sandbox run 2026-12-11 (Paddle sandbox MCP, sandbox key, key never written here): `POST /transactions` with one non-catalog item (USD 50.00, inline `price` plus a new product) failed with `transaction_default_checkout_url_not_set`: "Cannot create a transaction or open a checkout as no default payment link has been set for this account." Passing `checkout.url` did not bypass it. So even in sandbox a default payment link must be set in the dashboard first, and it is not optional per request. One sandbox product named "PayHub research test" may have been created by the first attempt. After setting the sandbox default payment link to a placeholder https URL through the API (`settings.checkoutUrl.update`; sandbox accepts any https URL, live needs an approved domain), the same call worked: status `draft` (no customer or address given), total `5000` USD, `checkout.url` = default link + `?_ptxn=txn_...`, `custom_data` returned, and `GET /transactions/{id}` returned the same status. A non-catalog item still needs a `product_id` (a product must exist first). Remaining to test: one custom-amount transaction, open `checkout.url`, pay with the test cards, confirm `transaction.completed` webhook fields (`data.id`, `data.details.totals`, currency), and read the CSP hosts from the console.

## Merchant side

- Live needs account verification and domain approval (not read in detail).
- Fees (public): 5% + 50 cents per checkout transaction; 3.5% for bank transfer invoicing; foreign exchange margin 2% for USD/EUR/GBP and 3% for other currencies. High volume is by quote.
- Paddle is the seller of record, so customers see Paddle on their statement and invoices (my inference from the MoR model; not checked on a statement).

## MCP / skills

| Item | What it does | Recommendation |
|---|---|---|
| Paddle Docs MCP, `claude mcp add --transport http paddle-docs https://paddlehq.mcp.kapa.ai` | Docs only, needs Google or GitHub login | Decline for now (not building). Adopt if the provider goes ahead |
| Paddle MCP (`https://mcp.paddle.com/mcp`, sandbox `https://sandbox-mcp.paddle.com/mcp`) | Acts on account data. Starts read-only under OAuth, but docs say destructive operations are not gated | Decline (live account access, no use case) |
| Agent skills (`npx skills add https://developer.paddle.com/`, plus a Claude Code plugin) | Instructions for writing integrations; no account access | Decline for now; adopt only if the provider goes ahead |

## Doc problems noticed

- Idempotency, card payment method and hosted checkout (mobile) pages return 404.
- The overlay checkout guide shows catalog price ids only. Opening a custom transaction is covered on a different page.

## Open risks

- **Acceptable use**: the AUP lists human services (consulting, IT, design), advertising and marketing services, reselling and payment services or Merchant of Record as prohibited. An agency taking payments for other brands is likely out of scope.
- No PKR.
- Paddle is the seller, so refund and chargeback control sits with Paddle, and PayHub's per-brand reporting would differ.
- No idempotency key found, so double click protection is on us.
- Seller-of-record name on invoices and card statements would be Paddle, not the brand.

## Questions for the merchant

- Can an agency collect payments from clients of several brands under one Paddle account? Does each brand need its own account?
- Is service work (design, marketing, consulting) allowed if invoiced as software or subscriptions?
- Is there an idempotency header on `POST /transactions`?
- What frame and connect hosts does Paddle.js need in a CSP?
- Is PKR planned? Which decline triggers exist in sandbox?
- Does a payment link on PayHub's domain (or a subfolder install) pass domain approval?
