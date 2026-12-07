# Dodo Payments research

Researched 2026-12-04. Sources (all read as markdown by adding `.md` to the page URL, all returned 200):
- https://docs.dodopayments.com/introduction
- https://docs.dodopayments.com/features/payment-methods
- https://docs.dodopayments.com/developer-resources/integration-guide
- https://docs.dodopayments.com/api-reference/introduction
- Also read: `developer-resources/checkout-session`, `dynamic-pricing-checkout`, `webhooks`, `mcp-server`, `build-with-ai-coding-agents`, `miscellaneous/testing-process`, `miscellaneous/merchant-acceptance`, `features/mor-introduction`, `features/adaptive-currency`, `api-reference/payments/get-payments-1`, `dodopayments.com/pricing`, and the GitHub repo `dodopayments/dodo-agent-plugin`.
- Not tested: no sandbox key was available, so no live API call was made. Context7 was not tried.

## Verdict

Technically it fits (hosted checkout by redirect, signed webhook, payment lookup). **The business rules are the blocker**: Dodo is a Merchant of Record for digital products, and its acceptance policy bans "manual digital services" (design, development, consulting, freelancing). A marketing or services agency may not be accepted. Ask Dodo in writing before any build.

## What Dodo is

- A Merchant of Record (MoR) for SaaS, AI and digital products. Dodo is the legal seller, appears on the customer's card statement, calculates and remits tax, and pays the merchant net payouts.
- 40+ payment methods in 220+ countries. Chargebacks stay with the merchant (disputed amount plus a dispute fee come off the balance).
- Fee (public pricing page): 4% + 40 cents per US transaction. International cards, local methods outside the US, BNPL and PayPal add more (1.5% to 3%). India domestic is 4% + 15 cents. No monthly fee.

## API summary

- Auth: `Authorization: Bearer <key>`. Test keys start `dodo_test_`, live keys `dodo_live_`. A key only works on its own host. Keys have per-resource access (None/Read/Write) and an optional IP allowlist.
- Hosts: test `https://test.dodopayments.com`, live `https://live.dodopayments.com`.
- Official SDKs: TypeScript, Python, Go, PHP, Java, Kotlin, C#, Ruby, Rust. A PHP SDK exists (not checked in detail).
- Create payment: `POST /checkouts` (checkout session). Returns `checkout_url`. The customer is redirected there. Each URL works once and expires after 24 hours (15 minutes with `confirm: true`). Create a new session per payment attempt.
- Also offered: **inline (embedded) checkout**, overlay checkout (modal), static payment links, mobile SDKs. See "Embedded checkout" below.
- Request needs a **product**: `product_cart: [{product_id, quantity}]`, `customer`, `return_url`, `metadata`.
- Response sample: `payment_id`, `status`, `total_amount` (smallest unit, e.g. 2999), `currency`, `created_at`. Payment detail also has `tax`, `settlement_amount`, `settlement_currency`, `payment_method`, `error_code`, `checkout_session_id`, `metadata`.
- Errors: JSON with `code` and `message`; branch on `code`. A failed payment has `status: failed` plus `error_code`.
- Rate limits: 40 per second and 240 per minute per business (higher tiers on request). 429 with `Retry-After`.

## Status source

- Webhook: yes, Standard Webhooks style. Headers `webhook-id`, `webhook-timestamp`, `webhook-signature` (HMAC SHA256 of `{id}.{timestamp}.{body}`, secret may start with `whsec_`). Same family as Whop in PayHub.
- Events for one-time payments: `payment.succeeded`, `payment.failed`, `payment.processing`, `payment.cancelled`.
- Event id: yes, `webhook-id` (use for dedupe). Events can arrive out of order.
- Retries: up to 8 attempts (immediately, 5s, 5m, 30m, 2h, 5h, 10h, 10h). Dashboard can replay failed messages. 30 second timeout.
- IPs: pool changes over time, Dodo says do not allowlist; verify the signature.
- Lookup: `GET /payments/{payment_id}` exists. Lookup by our own reference: not checked (`metadata` can carry our payment id).
- **PayHub rule fit:** signed webhook only, status from `payment.succeeded` (Whop style). No scoped lookup exception needed. Amount check needs care (see below).

## Fit with PayHub rules

| Area | Dodo | Note |
|---|---|---|
| Checkout | Hosted redirect, **inline (embedded)** or overlay | Redirect is simplest and needs no CSP change. Inline needs CSP hosts and an Apple Pay domain file (see below) |
| Credentials | One API key per merchant plus a webhook secret | Fits per-account client; encrypt both, not mass assignable |
| Status source | Signed webhook | Matches the webhooks-only rule |
| Dedupe / double charge | `webhook-id`; one-time checkout URL | Need a `ProcessedDodoEvent` style table. Create one session per payment and reuse it |
| Amount | Smallest currency unit for `product_cart[].amount` | Matches integer cents |
| **Arbitrary amount** | Only through a **Pay What You Want** product: one product, set a minimum, pass `amount` per session | Needed because PayHub amounts are free-form. Server must read the amount from the `Payment` record. Only one-time payments. Product base currency must be USD, GBP or EUR. No maximum, so cap in our code |
| **Tax on top** | Dodo adds tax as seller (tested: UK 20% on top). A tax-inclusive product keeps the total equal to our amount | Use a tax-inclusive product so the customer total equals the PayHub amount; compare webhook `total_amount` (to confirm in a real payment) |
| Currency | USD, GBP, EUR and 80+ local currencies. Non-USD/EUR/GBP settle in USD. PKR skipped (not needed) | Settlement conversion fee may apply (Adaptive Currency; not read in full) |
| Minimum | 0.50 USD, 0.50 EUR, 0.30 GBP one-time | Add a check in the form |
| Test cards | Success `4242424242424242`; decline `4000000000000002` (GENERIC_DECLINE); insufficient funds `4000000000009995`. Expiry 06/32, CVV 123 | Webhooks fire in test mode |
| PCI | Card entered on Dodo's page or Dodo's iframe | Dodo says the inline frame handles card data with no extra certification for us. Likely SAQ A (my inference; confirm with Dodo) |
| Wallets | Apple Pay, Google Pay, Cash App Pay, Klarna etc. are on Dodo's page | Nothing to host on our domain for redirect (my inference) |
| Refund | Supported (API exists, not read) | |

## Embedded checkout (inline)

Yes, Dodo has it. Read from `developer-resources/inline-checkout` (and `overlay-checkout`).
- How: create the session on the server, then the page loads the `dodopayments-checkout` SDK (npm or jsDelivr CDN), calls `DodoPayments.Initialize({mode, displayType: 'inline', onEvent})`, then `DodoPayments.Checkout.open({checkoutUrl, elementId})`. Dodo renders its own iframe in our container. Call `Checkout.close()` when the page unmounts.
- The customer first enters email, country and (where needed) ZIP, so tax and methods can be worked out. Then the card, wallets or local methods show. Prefill is possible, but the doc says the frame asks for these first; whether we can hide them was not checked.
- Rules from Dodo: we must show the complete frame including the footer (legal text), an item description, and subtotal, tax and total with currency. We cannot hide the footer.
- Events (`onEvent`): `checkout.opened`, `form_ready`, `breakdown` (subTotal, discount, tax, total, finalTotal in cents), `customer_details_submitted`, `pay_button_clicked`, `redirect`, `error`, `link_expired`. Options: `showTimer`, `showSecurityBadge`, `manualRedirect`, `payButtonText`, font settings, `compactFooter`.
- **Never trust these browser events for status** (PayHub rule). Status still comes from the signed webhook only.
- **Apple Pay on inline needs domain verification**: download Dodo's association file from Settings > Payment Methods > Apple Pay > Manage domains, then register our domain. Apple allows one file per domain, and PayHub already gives that file to Square or Revolut (`APPLE_PAY_PROVIDER`). So Apple Pay in embed mode would clash. Hosted redirect does not need it. Apple Pay is not available in overlay mode.
- CSP: the Dodo script and frame hosts must be added only on this pay page (exact hosts not checked; sandbox frame host is `test.checkout.dodopayments.com`).
- Compared with redirect: embed keeps the customer on our page and looks like Whop embed, but adds CSP and Apple Pay work and a Dodo footer on our page. Redirect is the safer first version.

## Real tests

Not tested. The user has a Dodo account with sandbox and live keys available (never paste them in notes). Test in sandbox before any decision:
1. Create a Pay What You Want product and a session with `amount` in test mode. Record the response.
2. Check whether tax is added and what `total_amount` and `tax` show in `payment.succeeded`.
3. Pay with the success and decline cards; confirm the webhook payload, the signature check, and the `metadata` echo.
4. Try GBP and confirm the settlement currency and fees.
5. Read `GET /payments/{id}` and see if a lookup by metadata or session id is possible.

## Sandbox test results (2026-12-04, test mode, API only)

Done with a test key from the user's own account (key never written here). No browser payment was made, so the success card, decline card and webhook payload are still **not tested**.

- **Key scopes needed:** `checkout_sessions:write` (a first guess of Payments Write was wrong), `products:read` (list) and `products:write` only if we create products by API, `payments` for lookups, `customers:write` was on the key (not proven needed). An IP allowlist blocks any caller not on it (`IP_ADDRESS_NOT_ALLOWED`).
- **Product is required:** a bare amount is refused. A Pay What You Want product (one-time) accepts `product_cart[].amount` in the product's currency in minor units. Amount below the product minimum returns 422 `REQUEST_AMOUNT_BELOW_MINIMUM`.
- **Session works:** returns `session_id` and `checkout_url` (`https://test.checkout.dodopayments.com/session/cks_...`). Customer email and name prefill is stored on the session (read back with `GET /checkouts/{id}`, which shows `payment_id`, `payment_status`, customer, not the amount). `metadata` was accepted.
- **Tax is added on top** of a normal product: UK customer on a 25.00 GBP product total 30.00 (20% VAT); a 25.00 USD product billed to a UK customer showed 30.00 USD. DE and FR VAT also added. US tax was 0 in sandbox (may differ live). A **tax-inclusive** product keeps the total at exactly 25.00 (tax is carved out of it), so the customer pays the PayHub amount but our payout is lower.
- **Currency follows the customer's country** unless we set `billing_currency`. A 25.00 GBP product billed to a US customer showed 32.33 USD. With `billing_currency: GBP` it stayed 25.00 GBP for US and DE customers. So PayHub must send `billing_currency` equal to the payment currency, and have one product per currency (USD, GBP) because the product's base currency matters.
- **Recommended Dodo setup for PayHub:** one Pay What You Want, one-time, tax-inclusive product per currency per Dodo account; each session sends `amount`, `billing_currency`, customer email and name, `billing_address.country` (and ZIP only if we collect it), `minimal_address: true`, `metadata.payhub_payment_id`.
### Card payments (hosted checkout, paid by the user, read back by API)

- **Success** (`4242...`, US billing, tax-inclusive 25.00 GBP product, `billing_currency` GBP): `status: succeeded`, `total_amount` 2500, `currency` GBP, `tax` 0 (US), `settlement_amount` 2500 GBP. `metadata` came back unchanged. Customer email and name were saved. Card fields shown: last four, network, issuing country, 3DS status.
- **Decline** (`4000000000000002`, UK billing): `status: failed`, `error_code: CARD_DECLINED`, plain `error_message`. `total_amount` was 2500 and `tax` 417 (inside the total), so on a tax-inclusive product **`total_amount` equals the PayHub amount** whatever the country.
- **Checkout page:** email and country were prefilled; a ZIP field was still shown (even with `minimal_address: true`); the customer returned to `return_url?payment_id=pay_...&status=succeeded|failed&email=...`. That query is browser-side and must never set status.
- **Status check without a webhook:** `GET /payments/{payment_id}` works, and `GET /checkouts/{session_id}` returns `payment_id` and `payment_status`, so a session id can find the payment even when the browser never returns. Our `payhub_payment_id` is in `metadata` on the payment.
- **Not tested yet:** the webhook itself (needs a public URL): signature check, `webhook-id` dedupe, event field names for `payment.succeeded` and `payment.failed`; refund; Apple Pay and Google Pay on the hosted page; 3DS card; a failed payment retried on the same session.

## Merchant side

- Sign up at app.dodopayments.com. Test mode works at once; live payments and payouts need account verification (ID from an eligible country plus passing the acceptance policy).
- **Merchant Acceptance Policy blocks (relevant to an agency):** #2 "Manual digital services" (custom design, development, coaching, freelancing or consulting sold over digital platforms), #10 licensed or expertise-based professional services, #3 products with limited or unclear value, #7 financial services. Dodo says if most of the value is human labour it will not be accepted.
- Physical goods and in-person services are also banned.
- Account is per business; unclear how multiple brands would map (one account per brand, or one product with brand in metadata). Not read.
- Payouts are net of tax and fees, so PayHub totals will not match bank deposits.

## MCP / skills

| Item | What it does | Recommendation |
|---|---|---|
| Dodo MCP server `https://mcp.dodopayments.com/mcp` (OAuth sign in, no key copied) | Searches the docs and SDK; runs TypeScript SDK code against the signed-in account in a sandbox (create payments, refunds, subscriptions) | **Adopt the docs and search use** during research and build. **Caution on live data**: it can act on a real account, so sign in to a test-mode account only. Add to the AGENTS.md "MCP servers" line if approved |
| `dodo-payments` skill, shipped in the `dodopayments/dodo-agent-plugin` repo (MIT, updated 2026-12-01, 10 stars) | Tells a coding agent how to build each Dodo integration | **Decline for now.** It is generic (Node, Python, Go style), not our Laravel/PayHub rules. Reconsider only if we go ahead; then read it first |
| Plugin install: `claude plugins marketplace add dodopayments/dodo-agent-plugin` then `claude plugins install dodopayments@dodopayments` | Installs the MCP server and the skill together | Do not install until the acceptance question is answered |

## Doc problems noticed

- Only the docs we read: no conflicts found. The payment-link `paymentAmount` is in major units while the API `amount` is in minor units (documented warning, easy to mix up).
- The payment methods page says PayPal is "temporarily unavailable".
- Some marketing pricing text was read from the pricing page HTML; confirm in writing.

## Open risks

- **Acceptance**: an agency taking payments for services may be refused or closed later; funds could be held on a policy breach.
- Tax and fee handling: customer total may differ from the PayHub amount; payout differs from payment.
- Dodo is the legal seller and the name on the card statement, which may confuse clients of the agency's brands.
- Currency rules per account may be needed (like Square and NMI); check USD, GBP and EUR behaviour.
- Chargebacks stay with us.
- A product is required for every payment (PWYW workaround).

## Questions for Dodo

- Will you accept an agency that bills clients for design, development and marketing work? If not, which of our use cases would fit?
- Can one account serve several brands with separate names on statements, or do we need one account per brand?
- On a Pay What You Want product, is tax added on top of `amount`? Can we turn it off, or send tax-inclusive amounts?
- Is there a lookup by our own reference (metadata or session id) besides `GET /payments/{id}`?
- Can we hide or prefill the email and country fields in the inline frame?
- Exact CSP hosts for the inline SDK and frame.
- Which SAQ type applies to redirect checkout?
- Fees for GBP and non-US cards, and the settlement currency conversion fee.
