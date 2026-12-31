# 0024. Ziina payment provider: reasoning

## Context

The agency now has a Ziina account and API key and wants PayHub to take payments through it. Ziina is a UAE payment company. Research and test results are in `docs/research/ziina.md`.

The forces that shape the design:
- Card data is in scope of PCI (the card security standard), so where the card is typed matters.
- Webhooks are signed only when we set a secret, carry no event id or signed time, and are retried 3 times.
- There is one webhook address per account, no cancel call, no list call and no confirmed way to make a create call safe to repeat.
- Test and real payments share one host and key, and replies do not say which is which.
- The key can move money out.

## Options considered

### Option 1: Redirect, signed webhook only
The webhook body completes the payment, as with Whop.

**Pros**: least code; follows the main project rule as written.
**Cons**: a lost webhook leaves a paid payment pending; with no event id or time, an old message can be replayed.

### Option 2: Redirect, webhook plus lookup, one row per link
Every signal triggers a lookup and one resolver writes the status.

**Pros**: survives lost and repeated messages; a late payment on an old link is matched.
**Cons**: a resolver, a sweep and one extra table to maintain.

### Option 3: Same, with the latest link kept in columns on `payments`
**Pros**: matches the Dodo table layout; less code.
**Cons**: replacing a link forgets the old one, and we do not know that a `failed` link is dead.

### Option 4: Embedded checkout
**Pros**: client stays on the pay page.
**Cons**: Ziina must approve every domain by hand; CSP and Apple Pay file changes, and that file already belongs to Square or Revolut.

## Rationale

Option 2. Ziina's messages are weak on replay and retry but its lookup is clean, so asking Ziina is both safer and simple. The saved rows cover the one thing not yet proven, whether a failed link can still be paid. Redirect needs no approval from Ziina and keeps card entry off our page. USD and GBP are already supported, while AED would touch forms, exports and dashboards. Test mode sits on the account because you chose to run it like your other sandboxes; the badge and the rule against old test links completing in real mode limit the risk.
