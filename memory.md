# Memory — Paddle provider spec 0019

Last updated: 2026-12-11

## What was built

Branch `feature/paddle-integration` (from staging, not pushed, 6 commits behind `origin/master`). No application code, docs only.
- `docs/specs/0019-paddle-payment-provider/index.md` and `rationale.md`: full build spec for Paddle as the thirteenth provider. Committed as `12de0812`. Status `Accepted` (standalone decision spec, no `docs/scope/` exists).
- Earlier commits: `docs/research/paddle.md` (research and sandbox results), and the `AGENTS.md` Viva and Clover bullets.
- Uncommitted: one line added to the root `AGENTS.md` under `## Specs` saying 0019 is accepted but not built; `.claude/settings.json` (plugin install) and this file.

## Decisions made

- Build Paddle in full even though the research verdict says its rules may refuse an agency taking payments for several brands. A live key needs Paddle's written approval first. No code guard was chosen. Sandbox work does not need it.
- PKR not needed. USD and GBP only, no currency lock on the account.
- Inline Paddle checkout inside PayHub's pay page after the consent gate (`@paddle/paddle-js` wrapper in `resources/js/lib/paddleEmbed.ts`). Redirect and overlay rejected.
- One Paddle product per account (`product_id`), price sent per payment as a non catalog item, tax inclusive (`tax_mode` internal) so the client pays exactly the PayHub amount. The same product works for USD and GBP.
- Status from the signed `transaction.completed` webhook only, exact `details.totals.total` and `currency_code` match, dedupe on `event_id`. No lookup fallback. Failed, canceled, paid and adjustment events only go to the attempt log. Refunds stay in Paddle's dashboard.
- Official `paddlehq/paddle-php-sdk` (build step 0 falls back to `Http` if it cannot do the calls). Many PayHub accounts, each with its own keys (`paddle_accounts` table).
- Default payment link is a small PayHub route `paddle/checkout?_ptxn=` that redirects to the payment's pay page.
- After the cross check: cancel, delete and expiry first cancel the Paddle transaction through the API (fail closed), plus a `paddle:cancel-expired-transactions` command. This replaced a 24 hour lock window.
- Frame stalls go to a `paddle_page_events` table shown to admins. Mismatch rule is the same as Dodo (stay pending, Sentry, final dedupe row).

## Problems solved

- Sandbox facts found (2026-12-11): one product backs both USD and GBP draft transactions. Tax inclusive keeps total equal to the sent amount (no address given, so non US tax is still unproven). Minimum payment is 70 cents and 55 pence, and below that Paddle returns `transaction_balance_less_than_charge_limit`. A default payment link must exist or creation fails with `transaction_default_checkout_url_not_set`.
- Sandbox now holds throwaway draft transactions and a placeholder default link. Nothing to clean up.

## Current state

- Spec accepted and committed. Cross check by another model was run and its fixes applied.
- `/audit` and `/sync` ran: nothing else to sync.
- Four contradictions from `/audit` are still open and need a decision: (1) root `AGENTS.md` says Viva and Clover are documented in `docs/agent.md`, which does not mention them; (2) `AGENT.md` says context lives in `CLAUDE.md`; (3) the parity skill and parity reviewer agent say eleven providers and miss Dodo (enum has twelve); (4) `notes.md` is tracked in git and holds an SSH key line and a Sentry DSN.

## Next session starts with

Either build it, or finish the housekeeping first.
- To build: run `/develop` on `docs/specs/0019-paddle-payment-provider/`. Start at build step 0 (SDK check), then migrations. Order is a Tracer Bullet thread to the sandbox.
- Before that, pull `origin/master` (6 commits behind) and decide which branch the earlier `AGENTS.md` Viva and Clover commit belongs on.
- Optional: fix the four contradictions above.

## Open questions

- Paddle's written answer on agency use, several brands under one account, and domain approval for a payment link (questions are in `docs/research/paddle.md`). Required before any live key.
- Staging checks listed in the spec: `transaction.completed` payload field names, tax inclusive total for payers outside the US (this blocks merge), whether `PATCH /transactions/{id}` can cancel a draft transaction, retry on a declined card, CSP hosts, GBP test card payment, idempotency header, SAQ type.
- Earlier memory (NMI provider, spec 0012) is only in git history.
