# 0018 Rationale: Dodo inline (embedded) checkout

## Context

> ⚠️ Premise note: the embed is a look and feel upgrade, not a new capability. Redirect already works and has no Apple Pay or CSP cost. The blocker for Dodo as a whole is still Dodo's acceptance of an agency (spec 0017, `docs/research/dodo-payments.md`), and this spec does not remove it. Build the embed only if the client look matters and Dodo accepts the business; the probe in Build plan step 1 is cheap and should come first.

Spec 0017 ships Dodo by redirect: the client leaves PayHub for Dodo's page and comes back. That works with no CSP change and keeps Apple Pay available on Dodo's page. It also sends the client to another site, which some brands do not want. Whop already offers an embed per account, so the pattern exists in PayHub.

Forces:
- PayHub's rule is that status comes from a signed webhook only. Dodo says the same about the inline frame: its events are hints, so the rule holds.
- Apple Pay on the inline frame needs Dodo's domain file at one fixed path, and this deployment serves that path to Square or Revolut. One file per domain cannot be split.
- The frame is drawn by Dodo, so PayHub controls neither its fields nor its footer. Dodo requires its footer, an item and price summary, and a refund policy link on the page.
- Whether the frame retries a failed card on the same session, and where it sends the client after payment, is not known yet. Staging showed the hosted page takes no retry on the same session.
- The team ships one provider change at a time and keeps `public/build` committed.

## Options considered

### Option 1: Keep redirect only

No code. Apple Pay stays available on Dodo's page, no CSP change, no new script on the money page.

**Pros**:
- Zero new risk or work.
- Apple Pay works.

**Cons**:
- The client leaves PayHub's page, which some brands do not want.
- No way to match the Whop embed experience.

### Option 2: Inline embed as an optional per account mode (chosen)

Add `checkout_mode` to the Dodo account. Embed accounts mount Dodo's inline frame in the pay page, using the same server created session and the same webhook. Redirect stays default.

**Pros**:
- Client stays on PayHub's page.
- No change to status, amount check, guard or webhook.
- Switching one account back to redirect is a select change.

**Cons**:
- No Apple Pay on embed (file clash).
- CSP hosts, a third party script, Dodo footer on PayHub's page, untested retry and return behavior.
- More front end code and one diagnostic table.

### Option 3: Overlay (popup) embed

Same idea with Dodo's modal. Simpler front end.

**Pros**:
- Less to build, less layout work.

**Cons**:
- Never shows Apple Pay, so it gains nothing over the inline frame in features and looks less native.
- Still needs the CSP and SDK work.

### Option 4: Embed replaces redirect for all accounts

One path to maintain.

**Pros**:
- Less code branching.

**Cons**:
- Every account takes the Apple Pay and CSP side effects at once, with no easy rollback.

## Rationale

Option 2 gives the client look the engineer wants while keeping the part that matters most for money: one session path and one webhook. The per account mode limits the blast radius, which matters because the frame's retry and return behavior are unknown today. Overlay (Option 3) saves little because the CSP and SDK work is the same and it loses the only embed that can show Apple Pay later. Replacing redirect (Option 4) removes the safe fallback.

Decisions made while writing (RECOMMEND items):
- **Consent on load, ticked by default**: the engineer picked the Whop style (frame on load). Consent is still recorded before any session is made, matching the Whop precedent. Runner up: after Pay now, which has one more click.
- **No Apple Pay in embed sessions**: removing `apple_pay` from the session's method list stops the frame showing a button that cannot complete. Runner up: leave the list alone and accept a broken button.
- **Quiet poll from `pay_button_clicked`**: no constant polling while the client fills the form, and the frame stays visible so a failed card can be retried.
- **Fallback redirect button when the frame does not load**: the saved session URL already works as a hosted page, so a stall never blocks payment.
- **All Dodo SDK names in one file** (`dodoEmbed.ts`), the same rule as `DodoClient` and `DodoWebhookPayload` for the server.
- **Package bundled and pinned**: no CDN host in the CSP and no silent version drift. Runner up: CDN script (rejected for the extra host).
- **Diagnostic table over log only**: support can see a stall on the payment page, as with NMI. Runner up: log and Sentry only.

## References

None requested.
