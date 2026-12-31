# Ziina research

Researched 2026-12-28. Sources: https://ziina.com/ , https://docs.ziina.com/getting-started , https://docs.ziina.com/developers/custom-integration , https://docs.ziina.com/api-reference/introduction.md , https://docs.ziina.com/llms.txt , https://docs.ziina.com/llms-full.txt , https://docs.ziina.com/api-reference/payment-intent/create.md , https://docs.ziina.com/api-reference/payment-intent/get.md , https://docs.ziina.com/api-reference/payment-intent/index.md , https://docs.ziina.com/api-reference/webhook/index.md , https://docs.ziina.com/api-reference/webhook/create.md , https://docs.ziina.com/developers/embedded-checkout , https://docs.ziina.com/supported-currencies.md , https://docs.ziina.com/test-cards.md , https://docs.ziina.com/developers/oauth-2.0.md , web search, https://github.com/api-evangelist/ziina (all read via WebFetch; browser tool not used, no pages returned 403). Test payments were run with our key on 2026-12-31 (see Real tests).

## Verdict

**Fits with exception.** Two checkout modes off the same payment intent — hosted redirect (default) or an embedded iframe (needs Ziina to whitelist the domain first) — same account-level split PayHub already models for Whop/Dodo. Webhook is HMAC-signed but carries no event id — so PayHub's own `payment_intents.id` + `status` pair must do the dedupe job, same shape as Revolut's `order_id:event_type` key. GBP and USD are both supported (plus AED, EUR, INR, and three Gulf currencies), so currency is not a blocker. Biggest open question: Ziina is a UAE Central Bank licensed entity — confirm it can legally take payments from a US/UK agency's clients before building.

## What Ziina is

- UAE-based fintech, licensed and regulated by the Central Bank of the UAE (Stored Value Facility provider license 2024; Exchange Business and Retail Payment Services licenses planned 2026).
- Consumer wallet app (P2P transfers, Tap to Pay, a Visa-branded card, a "Violet" no-FX-fee membership) plus business payment tools: Payment Links, a Payment Gateway, ZiiBoard (merchant dashboard), Shopify and WooCommerce plugins, and a custom REST API.
- Everything settles into the merchant's Ziina wallet in AED — Ziina converts any other currency "to AED at the time of payment using real time currency exchange rates."

## API summary

- Auth: `Authorization: Bearer <access_token>`, a long-lived token (JWT) generated once at `ziina.com/business/connect` → "Other builder or custom" (phone, OTP, email). Shown once, no console to view it again. No separate sandbox/live key pair was found — `test: true` on the request is what makes a payment intent a test one, same token.
- Host: `https://api-v2.ziina.com/api/...` for both the create and get payment-intent calls (no distinct sandbox hostname documented).
- Create payment: `POST /api/payment_intent` — required `amount` (integer, base/minor units, e.g. $10.50 = `1050`), `currency_code` (ISO-4217, e.g. `AED`, `USD`, `GBP`). Optional: `message`, `success_url`, `cancel_url`, `failure_url`, `expiry` (future unix ms), `allow_tips`, `test`, and a client-generated `operation_id` (UUID) that looks like the idempotency key for retries.
- Response: `id`, `account_id`, `amount`, `currency_code`, `status`, `tip_amount`, `vat_amount`, `fee_amount`, `settled` (amounts in the merchant's wallet currency), `redirect_url` (hosted page), `embedded_url` (widget — not documented further, see risks), `created_at`, `operation_id`, `card_details` (on completed payments: last four, brand, funding type, category, bin, issuer, country), `latest_error`.
- Status values: `requires_payment_instrument`, `requires_user_action`, `pending`, `completed`, `failed`, `canceled`.
- Get payment: `GET /api/payment_intent/{id}` — same fields, used for lookup/poll.
- Errors: `{message, code}` shape; no error code list found. Rate limits: not documented anywhere we read.
- BHD, KWD, OMR amounts must round to the nearest ten minor units (their examples use 3 decimal currencies). USD, GBP, AED, EUR, INR, QAR, SAR did not need special rounding in what we read.

## Status source

- Webhook: yes. `POST https://api-v2.ziina.com/api/webhook` with `url` and an optional `secret` registers it. Only one event exists: `payment_intent.status.updated`.
- Signed: yes — header `X-Hmac-Signature`, hex SHA-256 HMAC of the raw request body, keyed with the `secret` given at registration. **No timestamp is signed and no event id is documented** — so there's no built-in replay window and no `event_id` to dedupe on the way Stripe/Revolut/Whop do.
- Retries: "Ziina will retry 3 times" on a non-2xx response. No backoff schedule given.
- Payload: `{event, data: {id, account_id, amount, currency_code, status, card_details}}` — the example shows only final fields, no explicit `previous_status`.
- Lookup endpoint exists (`GET /payment_intent/{id}`), so a resolver pattern is possible.
- **PayHub rule:** given the missing event id and timestamp, treat this like the "scoped exception" family (Kurv/MPGS/Authorize.net style): the signed webhook is a trustworthy nudge (it does prove authenticity via HMAC, unlike Kurv/Viva), but completion should still require re-reading `GET /payment_intent/{id}` and matching amount + currency + `id`, and dedupe on `(payment_intent_id, status)` rather than a webhook event id, since none is given. Confirm with Ziina whether the same payload can be delivered twice for the same status.

## Embedded checkout (found on second pass, `docs.ziina.com/developers/embedded-checkout`)

Not redirect-only. The payment intent response carries both `redirect_url` and `embedded_url`; which one you use is a per-integration (account-level) choice, same shape as Whop/Dodo's `checkout_mode`.

- Mount: `<iframe src="{embedded_url}?version=latest" width="450px" height="820px" allow="payment">` (950px tall if `allow_tips` is on). `version=v1` pins a stable version instead of auto-updating latest.
- `locale=ar` query param for Arabic, English by default.
- Frame origin is `https://pay.ziina.com` — the one host PayHub's CSP would need to allow on an embed account's pay page.
- Status hints via `window.postMessage`: `{type: "ZIINA_PAYMENT_STATUS_CHANGE", data: {status: "COMPLETED"|"FAILED"|"CANCELED"}}`, origin-checked against `pay.ziina.com`. Docs state explicitly these are hints only — "ensures you have reliable payment confirmation even if the customer closes their browser" still requires the webhook, matching PayHub's existing rule that frame/page events never complete a payment (same as Dodo/NMI).
- Apple Pay on the embed needs a Ziina-supplied domain verification file at `.well-known/apple-developer-merchantid-domain-association`, **and** the domain must be separately whitelisted by Ziina support before the embed works there at all — manual approval, not self-service, unlike the redirect flow which needs no whitelisting.
- No PCI notes on this page either.

## Fit with PayHub rules

| Area | Ziina | Note |
|---|---|---|
| Checkout | Hosted redirect (`redirect_url`, no whitelisting needed) or embedded iframe (`embedded_url`, needs Ziina to whitelist the domain) | Account-level `checkout_mode` choice, like Whop/Dodo |
| Credentials | One bearer token per merchant from `business/connect`, no visible key-rotation UI | Store encrypted like other provider secrets; confirm if it can be regenerated |
| Status source | Signed webhook (HMAC-SHA256) + `GET` lookup | No event id/timestamp — resolver pattern recommended, see above |
| Dedupe / double charge | No event id; `operation_id` on create looks like an idempotency key but its matching behaviour on retry isn't documented | Confirm what happens when the same `operation_id` is POSTed twice |
| Amount | Integer minor units, e.g. cents | Matches PayHub's integer-cents rule |
| Currency | AED, USD, GBP, EUR, INR, BHD, KWD, OMR, QAR, SAR — all settle to AED | USD/GBP both usable; PKR not supported |
| Test cards and declines | 6 numbers listed, no stated decline/3DS behaviour per card | Must test in `test: true` mode to see actual outcomes |
| PCI | Not mentioned anywhere read | Hosted page, so SAQ A is the likely bar — not confirmed |
| CSP hosts | Not documented | None needed for the redirect flow; would matter if `embedded_url` turns out to be an iframe widget |
| Refund / capture | A Refund API and a Transfer (P2P) API exist per the GitHub profile/API index, not yet read in docs.ziina.com | Read `api-reference/refund` before building |

## Real tests

Run 2026-12-31 with our key (account "prismconsultant"), always with `test: true`, on Ziina's hosted page.

| Check | Result |
|---|---|
| Create and look up (USD, GBP, AED) | Works. 201 on create, 200 on lookup |
| `test` flag | **Not returned** by create or lookup. The pay page showed no test notice. We must save it ourselves |
| `settled` | Same currency as the payment in test mode, **not AED** as the docs suggest. Live not checked |
| `fee_amount`, `card_details`, `latest_error` | Not present in the replies seen |
| Pay with `4242...` (USD) | `completed` |
| Pay with `4000 0000 0000 0002` (GBP, entered as a new card) | `completed`, so it is **not** a decline card |
| Return URL | Sent to `success_url` exactly as given, nothing added |
| Lookup of `success_url`, `cancel_url` | Returned by lookup when set |
| Expiry | After `expiry` passes the status is `canceled` |
| Minimum | USD 0.50 refused (`TRANSFER_UNDER_MINIMUM`, at least 0.55 USD). GBP 0.50 accepted at create |
| Saved card | The page remembered the last card in the same browser |

Still not tested: the webhook body and signature (needs a public URL), a decline, retry after `failed`, tips or VAT, live mode.

## Merchant side

- Onboarding: phone + OTP + email at `ziina.com/business/connect`, token issued instantly, shown once. No mention of a review/approval wait, a sandbox-only mode, or tiered plans (unlike Kurv).
- No published fee table for the Payment Gateway/API found; the "zero currency fees" message is about the consumer Violet card, not merchant processing fees.
- ZiiBoard is the merchant dashboard (where a webhook secret and presumably account settings live), not yet explored.

## MCP / skills

| Item | What it does | Recommendation |
|---|---|---|
| `api-evangelist/ziina` GitHub repo | Independent third-party profile of Ziina's public API surface (OpenAPI specs, Postman/Open collections, an "MCP servers (1)" reference entry, a skill file `ziina-accept-a-payment.md`) — explicitly states "This is not our API", and the MCP server itself isn't included in the repo, just referenced | **Decline.** Not Ziina's own server, not a working implementation, just a documentation/rating profile. No official Ziina MCP server or agent skill found. |

## Doc problems noticed

- `getting-started` and `custom-integration` pages are thin — most real detail is spread across `api-reference/*` pages reached only through the llms.txt index, not linked from the top-level pages fetched first.
- `embedded_url` isn't mentioned at all on the top-level `getting-started`/`payment-intent/index` pages — the actual spec sits on a separate, unlinked `developers/embedded-checkout` page only reachable via `llms-full.txt`.
- No documented sandbox hostname — `test: true` on the live host is the only test mechanism described, which is unusual among PayHub's other providers (all of which have separate sandbox/live hosts or keys).
- No error code catalogue, no rate limit numbers, no stated replay-protection window on webhooks.

## Open risks

- Regulatory: UAE Central Bank licensed entity — need to confirm it can process payments for the agency's non-UAE clients/brands, and whether funds can be moved out of a UAE AED wallet to the agency's home currency/bank without friction.
- No event id on webhooks — dedupe design needs care (see Status source).
- Embedded checkout needs Ziina support to whitelist each domain by hand before it works — an unknown-length manual approval step, same category of risk as Whop/Square's Apple Pay domain registration.
- Single long-lived bearer token with no visible rotation flow — a leak has no documented revoke/rotate self-service path.
- PCI level, rate limits, and refund/idempotency mechanics are all unconfirmed from docs alone.

## Questions for the merchant

- Can a business outside the UAE (or serving non-UAE clients) use the Payment Gateway, and how does AED settlement convert back to USD/GBP for payout?
- How long does domain whitelisting for embedded checkout take, and is it required per-brand or per-account?
- Does the webhook payload ever repeat for the same `id` + `status` (need this to size a dedupe table), and is there a replay-protection timestamp we're missing?
- What's the full error code list and are there published rate limits?
- Is there a sandbox environment with its own host/keys, or is `test: true` on the production host the only option?
- What does each listed test card number actually simulate (success/decline/3DS), and are there decline-specific test cards?
- Is the bearer token rotatable/revocable without re-onboarding?
- Is there a published PCI attestation level for the hosted/embedded checkout?
