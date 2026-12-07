# 0018. Dodo inline (embedded) checkout as an optional mode per Dodo account

**Date**: 2026-12-05
**Status**: In Progress

## Summary

This spec adds an optional "embed" mode to the Dodo provider from spec 0017. In embed mode Dodo's payment form sits inside PayHub's own pay page (in a frame Dodo draws), so the client does not leave the page. Each Dodo account gets a `checkout_mode` of `redirect` (today's behavior, still the default) or `embed`. Nothing about how a payment is marked paid changes: only Dodo's signed webhook completes a payment, and the frame's browser events are hints only. The embed has no Apple Pay for now (cards and Google Pay only).

## Requirements

**User stories**:
- As an admin, I want to switch a Dodo account between redirect and embed, and switch it back, so I can try the embed on one account without touching the others.
- As a client on an embed account, I want to pay inside the pay page without being sent away, and see a clear result.
- As the business, I want a payment marked paid only from Dodo's signed webhook, never from what the frame or the browser says.
- As support, I want to see why a client's frame did not load or failed, on the payment page.

**Acceptance criteria** (the contract, each criterion is IDed and independently checkable):
- **AC-1**: `dodo_accounts` gets `checkout_mode` (`redirect` or `embed`, default `redirect`, not null). The admin Dodo account form has a select for it, validated with `in:redirect,embed`, and it can be changed at any time (both modes use the same session, so nothing is locked). Existing accounts migrate to `redirect` and behave exactly as before. Test connection is unchanged.
- **AC-2**: `showDodo` passes `checkoutMode` (`redirect` or `embed`) and `dodoEnvironment` (`test` or `live`, from the account's `environment`) as page props. `PayDodo.vue` renders the redirect flow of spec 0017 untouched when `checkoutMode` is `redirect`. The Dodo SDK package is loaded with a dynamic import only in the embed branch, so redirect pages do not download it.
- **AC-3**: A session created for an account in `embed` mode sends `allowed_payment_method_types` from `config('services.dodo.embed_payment_methods')` (default `credit`, `debit`, `google_pay`; no `apple_pay`). Redirect sessions keep `config('services.dodo.allowed_payment_methods')`. Every other session field, the amount rules, the lock, the limiter and the reuse and replace rules of spec 0017 (AC-6, AC-7) stay as they are, including that the endpoint takes no amount, currency, product or account from the request.
- **AC-4**: On an embed account the pay page works like the Whop embed: the consent box starts ticked, and on page load the page records consent (`storeConsent`), then calls `pay/{payment}/dodo/checkout`, then mounts the frame. No Dodo session is created before consent is recorded. The consent box is locked once the frame is mounted. If the box is unticked, nothing is mounted and the fixed consent message shows. There is no Pay now button while the frame is mounted.
- **AC-5**: The frame is mounted with the `dodopayments-checkout` package (exact version pinned, bundled by Vite): `DodoPayments.Initialize({mode, displayType: 'inline', onEvent})`, then `DodoPayments.Checkout.open({checkoutUrl, elementId})` with the URL returned by the checkout endpoint (https only, anything else is a failure). It is initialized once per page, opened once per session, and `Checkout.close()` runs on unmount and before any remount. Dodo's footer and legal text are never hidden or covered. No card value, token or Dodo text is stored by PayHub.
- **AC-6**: Under PayHub's own "Amount due" row, the page shows Dodo's required summary (item, subtotal, tax, total with currency) built from the frame's `breakdown` event (`finalTotal` for the total), display only. It is never used for status or for an amount check. If the event has not arrived, only PayHub's Amount due row shows. The shown total comes from Dodo; PayHub's Amount due always comes from `Payment.amount`.
- **AC-7**: Payment status stays webhook only. Frame events never set `Payment.status`. The existing poll (`pay/{payment}/dodo/status`, every 3 seconds while the tab is visible, 10 minute give up message, no Dodo call) starts quietly when the frame emits `pay_button_clicked` or when the client returns with a paid `returnStatus` or a saved wait, and a `completed` answer goes to the Success route. While polling, the frame stays visible so a failed card can be retried. The return handling of spec 0017 (AC-9) is unchanged.
- **AC-8**: Failure handling uses only fixed PayHub text. (a) If the frame has not reported `form_ready` within 15 seconds, or the SDK fails to load or open, the page reports it (AC-9), unmounts the frame and shows a fixed message with a "Pay on Dodo's page instead" button that redirects to the same saved checkout URL (https only). (b) On a frame `error`, a failed payment or `link_expired`, the page reports it and shows a fixed message with a "Try again" button, which calls the checkout endpoint again (the existing guard replaces a session where a payment already failed or that expired) and mounts a fresh frame. (c) A late success is never lost: the webhook still completes the payment, and a `completed` poll answer wins over any message.
- **AC-9**: The pay page reports frame stalls to `pay/{payment}/dodo/event` (`DodoPageEventRequest`) from a fixed list: `sdk_not_loaded`, `frame_not_ready`, `frame_error`, `link_expired`, `mount_failed`. The request carries only the event name, a short code and a short message from Dodo, cleaned (control characters removed, 255 characters at most). It never carries card values, the token, an amount, a name or an email. A named limiter `dodo-event` allows 20 requests per payment UUID per hour and 60 per IP per hour. The endpoint only writes a diagnostic row; it never sets status, never locks, and never calls Dodo. It returns 204, and 422 for an event name outside the list.
- **AC-10**: Each report is stored in a new table `dodo_page_events` (`payment_id`, `event`, `code`, `message`, `client_info` from `App\Support\ClientInfo`, `created_at`) and shown to admins on the payment page as a "Frame events" list. Rows are deleted with the payment.
- **AC-11**: Content Security Policy hosts for the embed come from `config('services.dodo.embed_hosts.{environment}')` (script, frame and connect lists) and are added by `SecurityHeaders` only on the pay page of a Dodo payment whose account is in `embed` mode. A redirect account's pay page, and every other provider's, get no change. The lists are filled from the staging check (AC-13).
- **AC-12**: The pay page is never rendered inside Dodo's frame. If Dodo returns the client to `return_url` inside the frame after payment, the page detects `window.self !== window.top` and shows only a blank "Payment received, confirming" notice in the frame while the top page keeps polling; if staging shows this does not work, the fallback is `manualRedirect: true` with `checkout.status` as the hint (a change to this spec, not a silent switch).
- **AC-13**: A staging check confirms or corrects every item under **Open questions** in `## Follow-up` before the first embed account goes live. Any Dodo event or field name that differs is fixed in one place, `resources/js/lib/dodoEmbed.ts`, and any CSP host difference in `config/services.php`.
- **AC-14**: Nothing outside the pay page, the account form, the CSP, the config and the new event table changes: `DodoWebhookController`, `HandleDodoWebhookJob`, `DodoSessionGuard`, the status endpoint, the amount check and the edit lock keep their code and their existing tests. No other provider is touched, so the provider parity sweep finds no new gap.

## Decision

**Chosen option**: Option 2: inline embed as an optional per account mode, with redirect staying the default.

PayHub keeps one session path (same server created session, same webhook) and adds an alternative front end for it. The mode is a column on the Dodo account, so a risky or untested account can stay on redirect.

**Implementation skills**: `laravel-best-practices` (`.claude/skills/laravel-best-practices/`) · `inertia-vue-development` (`.claude/skills/inertia-vue-development/`) · `wayfinder-development` (`.claude/skills/wayfinder-development/`) · `pest-testing` (`.claude/skills/pest-testing/`) · `provider-parity-check` (`.claude/skills/provider-parity-check/`)

## Rationale

Reasoning and options: see `rationale.md`.

## Feature design

**Data model sketch** (two small migrations):

- `dodo_accounts.checkout_mode`: string, not null, default `redirect`, values `redirect` or `embed`.
- `dodo_page_events`: `id`, `payment_id` (foreign key, `cascadeOnDelete`, indexed), `event` (string 32), `code` (string 64, nullable), `message` (string 255, nullable), `client_info` (string 255, nullable), `created_at`. No updates, no secrets.

Relationships: `payments` 1:N `dodo_page_events`. Nothing changes on `payments`.

**State transitions**: none new. `pending` goes to `completed` only on a verified, matching `payment.succeeded` (spec 0017).

**Page flow** (embed account): load, consent recorded, checkout endpoint, `Initialize`, `Checkout.open`, `form_ready`, client pays, `pay_button_clicked` starts the quiet poll, webhook completes the payment, poll sees `completed`, Success route. On failure see AC-8.

**API surface**:

| Endpoint | Method | Key inputs | Key outputs | Auth | Key errors |
|---|---|---|---|---|---|
| `dodo-accounts` store and update (existing) | POST/PUT | adds `checkout_mode` | row with `checkout_mode` | `role:admin` | 403, 422 |
| `pay/{payment}` (existing `showDodo`) | GET | payment UUID | adds `checkoutMode`, `dodoEnvironment` props | public (UUID) | as 0017 |
| `pay/{payment}/dodo/checkout` (existing) | POST | none | `{url}` or `{state:'waiting'}`, embed accounts send the embed method list | public (UUID), limiter `dodo-checkout` | as 0017 |
| `pay/{payment}/dodo/status` (existing) | GET | payment UUID | `{state}` | public (UUID), throttle 60 per minute | as 0017 |
| `pay/{payment}/dodo/event` (new) | POST | `event`, `code`, `message` | 204 | public (UUID), limiter `dodo-event` | 404, 422, 429 |

**Value sourcing**:

| Action | Value produced / displayed | Source |
|---|---|---|
| Account form | `checkout_mode` | admin input, validated `in:redirect,embed` |
| Pay page | `checkoutMode` | the payment's `dodo_accounts.checkout_mode` |
| Pay page | SDK `mode` (`test` or `live`) | the account's `environment` (`test_mode` becomes `test`, `live_mode` becomes `live`), passed as `dodoEnvironment` |
| Frame open | `checkoutUrl` | `{url}` from the checkout endpoint (the saved session URL) |
| Frame open | `elementId` | a fixed id of the page's container element |
| Session | payment method list | `config('services.dodo.embed_payment_methods')` for embed accounts, else `allowed_payment_methods` |
| Totals display | item, subtotal, tax, total, currency | the frame's `breakdown` event, display only; the Amount due row is `Payment.amount` |
| Consent | whether consent exists | the existing `payment_consents` record, `hasConsent` prop |
| Poll start | when to start | `pay_button_clicked` event, paid `returnStatus`, or saved wait in `sessionStorage` (hints only) |
| Frame event row | event name, code, message | request body, event name checked against the fixed list, text cleaned and cut to 255 |
| Frame event row | browser label | `App\Support\ClientInfo` from the request |
| CSP | allowed hosts | `config('services.dodo.embed_hosts.{environment}')`, only when the account is `embed` |
| Timeouts | frame ready wait (15 s), poll (3 s), give up (10 min) | constants in `PayDodo.vue`, same style as spec 0017 |
| Admin payment page | Frame events | `dodo_page_events` rows of the payment |

**Key invariants**:
- Only a verified, deduplicated `payment.succeeded` with matching account, amount and currency ever sets `completed`. Frame events, `breakdown` totals, the return query and the poll never do.
- An embed session never carries `apple_pay`, because the domain file for it is not served by this deployment.
- No Dodo session is created before consent is recorded.
- The event endpoint writes diagnostic rows only: no status, no lock, no Dodo call, no secrets.
- A client never sees Dodo error text from PayHub's own messages; the frame draws its own text, PayHub adds only fixed strings.

**Security model**:
- Account management stays `role:admin` only. Pay, checkout, status and event routes are public but scoped by the unguessable payment UUID, with limiters.
- **Compliance scope is PCI DSS.** Dodo says its frame handles all card data, so the target stays SAQ A (my inference, same as the redirect; confirm with Dodo or an assessor). The CSP adds only Dodo hosts, and only on embed accounts' pay pages.
- Embed shows Dodo as the seller on PayHub's own page (footer and legal text cannot be hidden). Chargebacks stay with the business, as in spec 0017.

**Configuration required**:
- `config/services.php` `dodo` block adds `embed_payment_methods` (`credit`, `debit`, `google_pay`) and `embed_hosts` per environment (`test_mode`, `live_mode`, each with `script`, `frame`, `connect` lists, filled by the staging check). Read with `config()`, never `env()`. No new `.env` variable.
- npm dependency `dodopayments-checkout`, exact version. Run `npm run build` (compiled assets in `public/build` are committed).
- In Dodo: nothing new. The same products, key and webhook as spec 0017.

**Critical test scenarios**:
- Happy path: an embed account's pay page gets `checkoutMode: embed`, records consent, creates a session with the embed method list, and the signed webhook completes the payment, verifies **AC-2**, **AC-3**, **AC-4**, **AC-7**.
- Redirect account: `checkoutMode: redirect`, session uses the original method list, page unchanged, verifies **AC-2**, **AC-3**.
- Failure case: no session is created when consent is not recorded, verifies **AC-4**.
- Failure case: a frame event or return query claiming success never changes `Payment.status`, verifies **AC-7**.
- Failure case: the event endpoint refuses an unknown event name (422), cleans text, and a repeat past the limiter gets 429, verifies **AC-9**.
- Failure case: a stalled frame writes a `dodo_page_events` row and the admin payment page lists it, verifies **AC-8**, **AC-9**, **AC-10**.
- CSP: an embed account's pay page has the Dodo hosts, a redirect account's page and a Stripe page do not, verifies **AC-11**.
- Auth: a non admin cannot change `checkout_mode`; an invalid mode gets 422, verifies **AC-1**.
- Regression: all existing Dodo webhook, guard, status and edit lock tests pass unchanged, verifies **AC-14**.

## Build plan

Order follows the Tracer Bullet approach (no build approach is recorded in `AGENTS.md`, noted default): a thin thread to the sandbox first, then thicken.

1. **Staging probe first**: open one test session in a throwaway page with the console open, record the CSP hosts, the event and field names, what happens after a paid return inside the frame, and a failed card retry. Fill `embed_hosts` and the Open questions. Satisfies **AC-12**, **AC-13**.
2. Migration for `checkout_mode`, model cast, admin form select, request validation, and the two new `config/services.php` keys. Satisfies **AC-1**, **AC-3**, **AC-11**.
3. `DodoClient` session creation picks the method list by the account's mode; props `checkoutMode` and `dodoEnvironment` in `showDodo`. Satisfies **AC-2**, **AC-3**.
4. `resources/js/lib/dodoEmbed.ts` (the only file that knows SDK and event names) and the embed branch of `PayDodo.vue`: consent on load, checkout call, mount, unmount, once only rules, and the totals summary. Dynamic import of the package. Satisfies **AC-4**, **AC-5**, **AC-6**.
5. Quiet poll start, return handling inside a frame, and the failure paths: 15 second timer, fallback redirect button, Try again with remount. Satisfies **AC-7**, **AC-8**, **AC-12**.
6. `dodo_page_events` migration and model, `DodoPageEventRequest`, the event route and limiter, and the admin payment page list. Satisfies **AC-9**, **AC-10**.
7. `SecurityHeaders` hosts for embed accounts only. Satisfies **AC-11**.
8. Pest tests for every scenario above, `npm run build`, then the sandbox run on staging. Satisfies **AC-13**, **AC-14** and verifies all.

## Consequences

**Positive**:
- The client stays on PayHub's page, like the Whop embed.
- Status, amount check, guard and webhook are untouched, so no new money path risk.
- Per account mode means redirect stays as the safe fallback, and rollback is one select.

**Negative / tradeoffs**:
- No Apple Pay on embed accounts. Redirect accounts still have it on Dodo's page.
- Dodo's footer, legal text and seller name show on PayHub's page and cannot be hidden.
- CSP now includes Dodo hosts on embed pages, and a new third party script (bundled) sits on the money page.
- The frame still asks for email, country and ZIP where tax needs it, even though we prefill what we know.
- Frame behavior is untested: retry on the same session, the return inside the frame, and the exact event names. The spec plans for the worst case but the build starts with a probe.
- Switching an account from redirect to embed while a session already exists keeps that old session (up to 24 hours), which may still show an Apple Pay button that cannot complete inside the frame.
- Extra code on a money page: one more front end branch and one more diagnostic table.

**Neutral**:
- Overlay (popup) is deliberately left out. Apple Pay as a third domain file owner is parked until Dodo answers whether its file can share a domain with Square's.
- `AGENTS.md` and `resources/js/pages/ClientPayment/AGENTS.md` need a line each after the build (`/sync`).

## Follow-up

**Open questions** (answered by the probe in Build plan step 1, AC-13):
- [ ] The exact CSP hosts for script, frame and connect in test and live.
- [ ] After a paid return, does Dodo load `return_url` inside the frame or in the top window? (AC-12)
- [ ] Does the inline frame allow a retry after a failed card on the same session, or does it show "Payment Failed" like the hosted page?
- [ ] The exact shape of the `breakdown`, `error`, `link_expired` and `pay_button_clicked` events, and the SDK version to pin.
- [ ] Does the 3DS bank page work from the frame (`redirect` event), and does it return?
- [ ] Do Google Pay and cards appear with `credit`, `debit`, `google_pay` only, and is the Apple Pay button gone?
- [ ] Ask Dodo in writing: can email and country be hidden when sent on the session, can their Apple Pay file share a domain with Square's, which SAQ applies to the inline frame, and is the footer text required on our page.

**Tools**:
- [ ] Dodo's MCP server (`https://mcp.dodopayments.com/mcp`) is still recommended for docs search, test mode account only. Not installed.

**Docs**:
- [ ] After the build, `/sync` adds the embed mode to the Dodo paragraph in `AGENTS.md`, the `PayDodo.vue` line in `resources/js/pages/ClientPayment/AGENTS.md`, and the research note.
- [ ] Update `docs/research/dodo-payments.md` with the probe results.
