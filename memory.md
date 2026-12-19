# Memory — Spec 0021: central dashboard customer list and history

Last updated: 2026-12-16

## What was built

- Spec only, no code yet: `docs/specs/0021-central-customer-list-and-history.md` (single file, status `Proposed`), committed as `82c49051` on new branch `feature/central-customer-history` (cut from `staging`, not pushed).
- It was accepted by the user without a cross check. No `docs/scope/` folder exists, so it is not on a scope; its 10 build tasks live in the spec's `## Build plan`.

## Decisions made

- Two read only endpoints in PayHub beside the summary: `GET /api/central/v1/customers` (paged, follows the window) and `GET /api/central/v1/customers/history?email=`. Dashboard pulls on demand (no push, no direct DB).
- Customer = `lower(trim(client_email))`. The list must equal the summary badge (`customers.new/existing`) through shared code: extract `CentralWindows` and `CentralCustomers` from `CentralSummary`.
- Window names match the summary: `today`, `this_month`, `last_30_days`, `all_time` (default `today`). `type` = new | existing | all. Sort newest `last_paid_at` first, 25 per page, max 100. Search on email or latest name, wildcards escaped. Row numbers are inside the window only.
- History returns every non deleted payment for the email (any status, max 100), each with attempts (newest 50, plus `attempts_total`). Attempt row = `at`, `status` (succeeded, failed, pending, unclear, cancelled), `reason` from a fixed label list. No raw gateway text, AVS/CVV letters or bodies.
- Sources: shared `payment_attempts` for Stripe, Revolut, Square, Viva, Whop, Clover, Dodo, Paddle; own tables for MPGS, Authorize.net, NMI, Kurv, Worldpay (one mapper class each).
- User chose the SAME token as the summary (against my recommendation of a separate scope). Guards added: `CENTRAL_API_CUSTOMERS_ENABLED` (default false, 404 when off) and an audit line with an HMAC of the email only.
- Own rate limit 30/min per token (summary stays 6). The token middleware hardcodes 6, so it must take a limit and counter name.
- Unknown email gives 404 `customer_not_found`; bad input gives 422 `invalid_request`; failures give 503 `customers_unavailable`.
- Dashboard (separate utility, `https://payhubcentral.bestsolutionadvisor.com/deployments/ebit`) adds a Customers card with a paginated table; row click opens history. History is per deployment, merging is the dashboard's job.

## Problems solved

- The v1 contract says the API never returns names or emails; the spec requires rewording that to apply to the summary only (AC-17).
- Clover has its own attempt table but also writes the shared log; use the shared log only to avoid double rows.

## Current state

Spec committed on `feature/central-customer-history`. Uncommitted and left alone on purpose: `.claude/settings.json`, `memory.md`, `docs/reviews/2026-12-14-feature-paddle-integration.md`. Keep them out of commits.

## Next session starts with

Run `/clear`, then `/develop` on spec 0021, starting at build step 1 (extract `CentralWindows` and `CentralCustomers`, summary output unchanged, existing summary and sample drift tests must pass). Use `php artisan test --parallel`.

## Open questions

- Exact outcome words in the five older attempt tables, to confirm the label list (build step 7).
- Whether terminal Kurv and Worldpay lookup rows count as attempts (spec assumes yes).
- Lookup by `lower(trim(client_email))` cannot use the index; measure on production size, add a generated column if slow.
- How long the dashboard may keep customer emails, and whether it caches replies.

## Carried over from the Paddle session (spec 0019, still open)

- Branch `feature/paddle-integration` is on `staging`, not `master`. Live keys and the merge to `master` wait for Paddle's written approval of the agency use and domain.
- Still to do: try the two review fixes on staging, decide the 5 minor and 2 nit review findings, run the six "Remaining on staging" checks in `docs/specs/0019-paddle-payment-provider/verify.md`, then `/architect` for AC-5 (no country prefill) and `/sync` for AGENTS.md (thirteen providers), `docs/agent.md` and the parity skill and agent.
