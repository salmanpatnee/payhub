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

Researched again 2026-12-05 (Dodo docs pages `developer-resources/inline-checkout`, `overlay-checkout`, `features/single-page-checkout`, `features/payment-methods/digital-wallets`, read as markdown, plus Context7). Not tested in a browser yet.

**Verdict: it fits PayHub's rules, but it is a bigger job than redirect and Apple Pay is the catch.** Status can stay webhook only. Recommend keeping redirect as the default and adding embed later as an option per account (like Whop's `checkout_mode`), only if the client look matters.

How it works
- The server still creates the session (`POST /checkouts`, same code as today). The pay page then loads `dodopayments-checkout` (npm, or `https://cdn.jsdelivr.net/npm/dodopayments-checkout@latest/dist/index.js`), calls `DodoPayments.Initialize({mode: 'test'|'live', displayType: 'inline', onEvent})`, then `DodoPayments.Checkout.open({checkoutUrl, elementId, options})`. Dodo draws its own iframe in our `<div>`. `Checkout.close()` on unmount. Options: `showTimer`, `showSecurityBadge`, `manualRedirect`, `payButtonText`, `fontSize`, `fontWeight`, `compactFooter` (SDK 2.2.0+).
- Overlay (modal) is simpler but has **no Apple Pay**. Inline is the only embed with Apple Pay.
- Same product setup as redirect: Pay What You Want, tax inclusive, one per currency. The session `amount`, `billing_currency` and `metadata` do not change, so amount rules and the webhook amount check stay as they are.
- The frame first asks for email, country and ZIP where tax needs it. Details set on the session are locked, like redirect (`allow_customer_editing_*` flags exist). With single page checkout the frame shows email, wallets, method list and Pay Now on one page, `minimal_address` is on by default. Whether the email and country fields can be fully hidden: not checked, Dodo says prefill only.

Status and return (the PayHub rule holds)
- Dodo says it plainly: do not rely on inline events for payment success or failure; use webhooks as the main source and poll your own server as a fallback. That is exactly the current `PayDodo.vue` design (poll `/pay/{uuid}/dodo/status`).
- Events (`onEvent`): `checkout.opened`, `form_ready`, `breakdown` (prices and tax, use `finalTotal`), `customer_details_submitted`, `pay_button_clicked`, `redirect` (for example to a bank page), `error`, `link_expired`, `payment_method_selected` (SDK 2.1.1+). With `manualRedirect: true` it also emits `checkout.status` (payment outcome) and `checkout.redirect_requested` (URL to open). All of these are browser hints only; use them to show "We are confirming your payment" and start the poll, never to set status.
- After payment Dodo still sends the customer to `return_url` with the same query unless `manualRedirect` is on or `redirect_immediately` is used. The existing return handling (paid, failed, cancelled) would still be needed, or we use `manualRedirect` and handle it in the page.
- 3DS: handled by Dodo inside or from the frame (the `checkout.redirect` event covers bank pages). Staging already proved 3DS on the hosted page; the embed was not tried.
- Failed attempt: on the hosted page Dodo shows "Payment Failed" and takes no retry on the same session (staging, 2026-12-05). Whether the inline frame lets the customer retry on the same session is **not checked**. If it behaves the same, keep our existing replace-the-session step before each new Pay now.

Rules Dodo puts on the page
- Show the full frame including the footer (Dodo legal text, terms of sale, privacy). Cannot hide it. Also show an item description, subtotal, tax and total with currency (use `checkout.breakdown`), and a refund policy link if ours differs. Our consent box and Terms, Refund and Privacy links stay.
- The page shows Dodo as the seller, so brand pages will show Dodo text. Same as redirect, but visible on our own page.

Apple Pay, Google Pay
- Google Pay and cards work in both inline and overlay with no domain setup.
- **Apple Pay on inline needs our domain verified in Dodo** (Settings > Payment Methods > Apple Pay > Manage domains: download file, register domain, host it at `https://<domain>/.well-known/apple-developer-merchantid-domain-association`, HTTPS, no redirects, `Content-Type` `application/octet-stream` or `text/plain`, then Verify). Hosted redirect needs none.
- **Clash:** Apple allows one file per domain and PayHub gives it to Square or Revolut (`APPLE_PAY_PROVIDER`, served by `AppleDomainAssociationController`, never a static copy in `public/.well-known`). A deployment cannot serve both Dodo's file and Square's. So on a site where Square or Revolut owns Apple Pay, Dodo embed would have no Apple Pay (cards and Google Pay still work). Possible fix: add `dodo` as a third owner (`resources/apple-pay/dodo`) for a site that has no Square or Revolut Apple Pay. My inference: Apple's file is tied to one merchant identity, so two files cannot share the same path; confirm with Dodo whether their file can sit beside another provider's.
- Folder installs (such as `/payhub` on a shared domain) cannot serve the root `.well-known` path from the app; the file must be copied by hand to the domain root (see root `AGENTS.md`).

Security and CSP
- PCI: Dodo says the frame handles all card data with no extra certification for us. Likely SAQ A, same as redirect (my inference, ask Dodo).
- CSP: not documented on the pages read. Expect to add Dodo's script host (jsDelivr if we use the CDN, or none if we bundle the npm package), and `frame-src` plus `connect-src` for the checkout host (`test.checkout.dodopayments.com` in test; the live host was not read). Add them only on the Dodo pay page, like NMI and Whop. Find the exact hosts by opening the embed in a browser with the console open, or ask Dodo.

Work needed in PayHub (rough)
- New `checkout_mode` on `dodo_accounts` (`redirect` or `embed`), a migration and admin form field, as Whop did.
- `PayDodo.vue`: embed branch that mounts the frame after consent, shows the required totals, listens to events, starts the existing poll; keep the "Check my payment" safety net.
- `SecurityHeaders`: Dodo hosts for embed accounts only. Apple Pay owner option if wanted.
- Pest tests for the CSP and the account mode; the webhook, guard and status code stay unchanged.
- Dodo SDK in the bundle: new npm dependency, and `npm run build` (assets in `public/build` are committed).

Compared with redirect
- Pros: customer stays on our page, looks like the Whop embed.
- Cons: CSP work, Dodo footer and legal text on our page, Apple Pay clash, more front end code, an untested retry and 3DS path.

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
- Exact CSP hosts for the inline SDK and frame (live and test).
- Can the inline frame retry after a failed payment on the same session, or does it show "Payment Failed" like the hosted page?
- Can Dodo's Apple Pay domain file share a domain that already serves another provider's file (Square, Revolut)?
- Can email and country be hidden in the inline frame when we already send them on the session?
- Which SAQ type applies to redirect checkout?
- Fees for GBP and non-US cards, and the settlement currency conversion fee.
