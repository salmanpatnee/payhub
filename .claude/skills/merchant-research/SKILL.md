---
name: merchant-research
description: Research a new payment merchant or provider for PayHub from its name and documentation URLs, then report findings in plain simple words and save them to docs/research/<merchant>.md. Use when the user gives a merchant/provider/gateway name (and docs links) and wants to know if and how it can be integrated, its API, webhooks, fit with PayHub rules, risks, and whether it has an MCP server or agent skill.
---

# Merchant research

Input: merchant name + documentation URLs (ask for the name only if missing; find docs yourself if no URLs).
Output: a short plain-language reply, plus `docs/research/<merchant>.md`.

Read `references/report-template.md` for the file layout. Look at `docs/research/kurv.md`, `nmi.md` and `whop.md` for tone and depth.

## Rules

- Plain, simple words. Short sentences. Lead with the verdict.
- Facts only from sources you read. Mark anything guessed as "my inference" and anything not checked as "not checked".
- Date the research (today's date) and list every source URL.
- Never write API keys, tokens or secrets in the file or the reply (not even from URLs or screenshots).
- No code changes. Research only.

## Steps

1. **Read the docs.** Open the given URLs (browser first, then fetch; some sites return 403 to fetch, so say so). Also try Context7, a web search, and open-source plugins (e.g. WooCommerce) to see real behaviour. Note doc typos and conflicts.
2. **API basics.** Auth method, sandbox and live hosts, how to create a payment, what comes back, amount units (cents or whole units), error codes, rate limits.
3. **Status source.** Is there a webhook? Signed? Event id? Can we look the payment up by id? Decide which PayHub rule applies:
   - Signed webhook, status from webhook only (Stripe, Whop style), or
   - The scoped exception: webhook or poll only triggers a read-only lookup, one resolver writes status (Clover, MPGS, Authorize.net, Kurv, NMI, Worldpay style).
4. **Fit with PayHub rules.** Embedded fields or hosted redirect. Currencies (USD, GBP, PKR). Per-account client and encrypted keys. Test cards and how to trigger a decline. Idempotency or double-charge risk. PCI level (SAQ A vs A-EP, ask the acquirer if unsure). CSP hosts needed. Apple Pay or wallet needs. Refunds.
5. **Real tests.** If sandbox keys are available (ask the user, never store them), try a create-payment call and record the exact status and error text (keys removed). If none, write "not tested" and list what to test.
6. **Merchant side.** Plan or tier limits, app or connection setup, how keys are issued, more than one product (e.g. Kurv has four), approval time, fees if public.
7. **MCP and skills check.** Search for an MCP server (docs MCP, account MCP) and agent skills (the merchant's GitHub, skills.sh, web search "<merchant> MCP", "<merchant> agent skill"). For each found: what it does, whether it reads docs only or acts on live account data, and a recommendation: **adopt**, **decline** (with reason), or **none found**. Mention it in the reply too. If adopting, note the line to add to the AGENTS.md "Agent skills" list.
8. **Verdict.** One of: fits, fits with exception, not feasible. Then open risks and questions to ask the merchant.

## Reply format (plain, short)

1. **Verdict** (1-2 lines).
2. **How it works** (3-5 bullets: checkout type, how status comes back, currencies).
3. **Risks / unknowns** (bullets).
4. **MCP / skills** (adopt, decline, or none found).
5. **Questions for the merchant**.
6. File path of the saved notes.

Keep the reply under about 25 lines. Put the detail in the file, not the chat.
