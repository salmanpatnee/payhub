# <Merchant> research

Researched <YYYY-MM-DD>. Sources: <list of URLs read, and what failed, e.g. "pricing page returned 403 to fetch">.

## Verdict

<fits / fits with exception / not feasible, in one or two plain sentences>

## What <Merchant> is

- <what they do, regions, products>

## API summary

- Auth:
- Sandbox / live hosts:
- Create payment:
- Response:
- Amount units and currencies:
- Errors and rate limits:

## Status source

- Webhook: <yes/no, signed?, event id?, retry>
- Lookup endpoint: <yes/no>
- PayHub rule: <webhooks only / scoped read-only lookup exception, and why>

## Fit with PayHub rules

| Area | <Merchant> | Note |
|---|---|---|
| Checkout | embedded / redirect | |
| Credentials | | per-account client, encrypted |
| Status source | | |
| Dedupe / double charge | | |
| Amount | | integer cents |
| Currency | | USD / GBP / PKR |
| Test cards and declines | | |
| PCI | | SAQ A vs A-EP |
| CSP hosts | | |
| Refund / capture | | |

## Real tests

<what was run, exact status and error text with keys removed, or "not tested" plus what to test>

## Merchant side

<plan or tier limits, connection or app setup, keys, other products, approval time, fees>

## MCP / skills

| Item | What it does | Recommendation |
|---|---|---|
| <MCP server or skill, or "none found"> | docs only / acts on live data | adopt / decline (reason) |

## Doc problems noticed

- <typos, conflicts, missing pieces>

## Open risks

- <bullets>

## Questions for the merchant

- <bullets>
