# 0017 rationale: Dodo Payments as the twelfth provider

Evidence and sandbox results: `docs/research/dodo-payments.md` (2026-12-04).

## Context

> ⚠️ Premise note: Dodo is a Merchant of Record built around a product catalogue, so it cannot take a bare amount the way Stripe or Square do. PayHub's amounts are free form, so every payment has to ride on a Pay What You Want product, and Dodo adds tax as the seller unless the product is tax inclusive. Both are workable (tested in the sandbox on 2026-12-04) but they are the reason this provider needs a product setup step per account and an exact amount check, which the other providers do not. The engineer also reports Dodo's acceptance policy (which restricts manual digital services) is cleared for this business; that is a business fact this spec relies on and does not verify.

PayHub needs another card payment provider for brands whose clients are better served by Dodo. Eleven providers already run in parallel behind the `PaymentProvider` enum, each with its own account table, pay page, webhook handling, CSV export and dashboard surfaces. A twelfth must follow the same rules: amounts come from the server side `Payment` record, status comes from a verified signal and never the browser, secrets are encrypted per account, and every provider surface is covered.

Dodo's facts that shaped the design:
- A checkout session is created from the server and returns a single use link that expires after 24 hours. The same session can carry customer details, a billing currency and a list of allowed payment methods.
- Dodo signs webhooks in the Standard Webhooks style with a unique `webhook-id`, retries up to 8 times over about 27 hours, and the dashboard can replay them. A payment can also be read back by id, and a session shows its payment id and status.
- By default a customer in another country sees a converted currency and tax added on top. Sandbox tests showed that a tax inclusive product plus `billing_currency` keeps the client's total equal to the amount PayHub sent.
- Hosted checkout works with no change to the Content Security Policy. Dodo's embedded checkout needs Dodo's own Apple Pay domain file, and PayHub already gives that single file per domain to Square or Revolut.
- Declines return an error code (`CARD_DECLINED`), and the sandbox has success and decline test cards.

Without a decision, the business cannot take Dodo payments, or an ad hoc integration would repeat the problems earlier providers hit (stale amounts, status from the browser, missed provider surfaces).

## Options considered

### Option 1: Hosted checkout by redirect, status from the signed webhook only

PayHub creates a session from the payment record and redirects the client to Dodo's page. Only a verified, deduplicated `payment.succeeded` with an exact amount match completes the payment. One read only look at an expired session guards against a double payment.

**Pros**:
- Smallest build and smallest security surface: no card fields, no Content Security Policy change, no Apple Pay file clash.
- Same trust rule as Whop, so no new scoped exception to explain or test.
- Card data never touches PayHub's page, so the target stays SAQ A.

**Cons**:
- The client leaves PayHub's page and sees Dodo's name, and still types a ZIP in some countries.
- A missed webhook leaves a paid payment `pending` until Dodo's retries or an admin replay.

### Option 2: Embedded (inline) checkout on PayHub's pay page

Dodo's script renders its frame inside PayHub's page, with browser events used only for display.

**Pros**:
- The client stays on PayHub's page and the look matches the brand better.

**Cons**:
- Needs the Dodo script and frame hosts in the Content Security Policy (exact hosts not yet found) and a Dodo footer on our page.
- Apple Pay on the embed needs Dodo's own domain file, which clashes with the one already given to Square or Revolut. Overlay mode has no Apple Pay.
- More code and more untested surface for no change in what gets paid.

### Option 3: Redirect plus a read only resolver that writes status

As Kurv and NMI do: a poll, a sweep and the webhook trigger a lookup of `GET /payments/{id}`, and one resolver writes `completed`.

**Pros**:
- Recovers a paid payment even when every webhook is lost.

**Cons**:
- Adds a resolver, an attempts table, a sweep and a second status writer for a provider whose webhook is signed and retried for about a day.
- Widens the "webhooks only" rule with another scoped exception.

## Rationale

Option 1 fits the forces in Context. Dodo signs its webhooks, gives each one a unique id, retries for roughly a day and lets an admin replay them, so the reason earlier providers needed a lookup (an unsigned or missing webhook) does not apply, and Whop already proved the webhook only pattern in this app. The redirect also removes the two costs Option 2 would add, the Content Security Policy work and the Apple Pay file clash, while the client's amount is already guarded by the tax inclusive product and the exact amount check. Embed and a resolver can be added later by their own spec if staging shows a real need.

The one read of an expired session is not Option 3. It never writes status; it only decides whether PayHub may create a replacement link. A first idea to replace the link at 23 hours was dropped, because for an hour two links could both pay. Replacing only after expiry, behind that read, closes the gap.

Choices inside Option 1 and why:
- **Two products per account, ids pasted by an admin**: the key then needs no `products:write`, and Test connection catches a wrong product (tax exclusive, wrong currency, high minimum) before a client hits it. Runner up: PayHub creating the products by API.
- **Webhook set up by hand in Dodo's dashboard**: no register command and no webhooks permission on the key. Runner up: a `dodo:register-webhook` command like Whop's.
- **Hand written signature check**: the same approach as `WhopWebhookSignature`, no new dependency on the one check that decides whether money is marked paid. Runner up: a Standard Webhooks package.
- **Failed and cancelled events as attempt rows, no status change**: shows admins the decline reason in the shared `payment_attempts` log (spec 0016) without ending a payment the client may still retry. Runner up: set `failed`.
- **Cards, Apple Pay and Google Pay only**: keeps Dodo's extra fees on BNPL, PayPal and some local methods out of the bill whatever the dashboard says. Runner up: follow the dashboard.
- **Nothing locked on the client's details**: the client's real country decides tax, so locking the country the agent typed could be wrong. Runner up: lock name and country.
- **Official PHP SDK behind `DodoClient`**: the engineer chose the SDK over my recommendation of Laravel's `Http` client. `Http` would add no dependency and match Whop and Kurv. The SDK is acceptable because `DodoClient` still wraps it, so field names stay in one class, but it puts a new, unproven (for this app) package on the money path. Build step 1 checks the SDK covers the calls and falls back to `Http` behind the same class if not.

Changes after an independent cross check (a read only review on a different model):
- The webhook job now runs inside the request, so a job that throws makes Dodo retry. An after response job would have lost the retry.
- The edit lock became permanent once a session exists. It replaces an expiry based unlock that clock differences or a payment still processing could break. Runner up: unlock after expiry.
- Session expiry is stamped after Dodo replies and gets a 10 minute grace period, and the guard read fails closed.
- The payment is looked up including soft deleted rows, so money for a deleted payment is raised as an error and never silently dropped.
- A maximum amount, a refund runbook and a Sentry alert were added, because Dodo sets no maximum and a mismatch takes money without completing the payment.
