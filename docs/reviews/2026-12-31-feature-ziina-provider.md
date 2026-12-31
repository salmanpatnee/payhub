# Review, feature/ziina-provider, 2026-12-31

**Reviewed by**: Claude Opus 5.6 (author on Sonnet, as reported by the session that asked for this review)
**Scope**: 88 files, branch vs staging (merge base `c3d34a0b`), with uncommitted and untracked files, without `public/build`
**Verdict**: Changes requested

## Summary

This adds Ziina as the fourteenth payment provider. The client pays on Ziina's page, and PayHub marks the payment paid only after asking Ziina itself. The money rules are solid: the amount comes from the server, one class writes the status, and test links, deleted payments and wrong amounts are handled safely. I found no way to mark a payment paid wrongly.

Three things should be fixed first: the "Check again" button does not check anything, a failed link may lock a payment for good, and several of the spec's test scenarios have no test.

The full test suite passes (1838 passed, 15 skipped, 1 incomplete, 0 failed). Nothing was run against Ziina and no page was opened in a browser. The findings come from reading the code.

## Major

### 🟠 "Check again" never checks, and the client can get stuck, `resources/js/pages/ClientPayment/PayZiina.vue:188`
**Problem**: After 2 minutes the page stops polling and shows "Still confirming your payment" with a "Check again" button. The start time stays in the browser tab's storage. The button only reloads the page, which reads that old time and gives up again at once (lines 190 to 195), without one status call. Opening the page does not make the server ask Ziina either.
**Why it matters**: If the webhook is late or not registered, the button does nothing until the 10 minute sweep runs. If the link was cancelled or failed, the client never gets Pay now back in that tab, and is told a receipt will come by email. A new "success" return in the same tab can also show the timed out page straight away. Kurv has the same code but waits 10 minutes, so it shows far less often there.
**Suggested fix**: Make "Check again" start a fresh 2 minute wait, or always make at least one status call before giving up. Also start a new time on every `success` return.

### 🟠 A failed link may lock the payment for good, `app/Models/ZiinaIntent.php:40`
**Problem**: A `failed` link counts as open until Ziina reports `canceled`. The research only saw an unpaid link become `canceled` after it expired. Nobody has seen what happens to a `failed` one. If it stays `failed`:
- Pay now is refused forever once under 5 minutes remain (`ZiinaPaymentController.php:107`).
- The page says "We are checking your payment. Please do not pay again" after a plain decline.
- Staff cannot change the amount, currency, account or brand, or delete the payment.
- The account's API key can never be changed (`ZiinaAccount.php:44`), and the link is looked up every day with no end.

**Why it matters**: One declined card could make a payment impossible to pay or fix without a database edit. The code follows the spec, and the spec lists this as a check before live, but there is no way out if the answer is bad.
**Suggested fix**: Settle this on staging before live. The safer rule is to treat a `failed` link as closed once `expires_at` has passed by a small margin and a fresh lookup still says `failed`. This changes AC-4 and AC-10, so update the spec first.

### 🟠 Important rules have no test, `tests/Feature/ZiinaTest.php:1`
**Problem**: The 17 tests cover the core well, but these branches have none:
- The status endpoint: all four states, and the 5 second lookup limit.
- Editing a payment with an open link (AC-10). Only delete is tested.
- A test payment is not sent to the sales portal (AC-11).
- A second paid link (`duplicate`), and a cancelled or moved payment (AC-14).
- Checkout when the link is `pending`, too close to expiry, made in the other mode, or the account is inactive.
- An agent without a Ziina slot (AC-1), and saving an account without showing the key.
- The attempt rows for a cancelled link and an expired link.

Two shared tests also list every provider except Ziina: `GuestThemeTest.php:196` (each pay page in each theme) and `CentralCustomersTest.php`.
**Why it matters**: The spec names the edit lock, portal skip and agent slot as critical scenarios. `verify.md` also shows most of these as not run in the app, so nothing covers them today.
**Suggested fix**: Add these tests with `/test`, and add `ziina` to the two shared lists.

## Minor

### 🟡 A client who has paid can be told to try again, `resources/js/pages/ClientPayment/PayZiina.vue:253`
**Problem**: The server answers 409 for both "busy" and "unavailable", and the page shows "Your payment is being prepared" for both. The `unavailable` text is never used. If Pay now finds that the old link was already paid, the server completes the payment and answers `unavailable`, but the client sees "Try again".
**Why it matters**: There is no double charge, but it is confusing. A switched off account also gives an endless "try again".
**Suggested fix**: Read the `message` in the reply. On `unavailable`, reload the page, so the server shows the success or unavailable page.

### 🟡 The expiry time may change by itself on some databases, `database/migrations/2026_12_31_000003_create_ziina_intents_table.php:20`
**Problem**: `expires_at` is the first required timestamp in the table and has no default. When `explicit_defaults_for_timestamp` is off (common on older MySQL and MariaDB), the database sets such a column to the current time on every update. The local database has it on. I could not check the live servers.
**Why it matters**: Every lookup updates the row. On such a server the link would look expired after the first lookup, so Pay now would refuse to reuse it.
**Suggested fix**: Use a `dateTime` column, or make it nullable. Check the setting on the live servers too, because `worldpay_pages` has the same column type.

### 🟡 A lookup can be lost when a payment has two links, `app/Services/Ziina/ZiinaChargeResolver.php:42`
**Problem**: The lock is per payment, but the "check again" flag is per link. If link A is being checked when the webhook for link B arrives, B's flag is set but A's run only reads A's flag.
**Why it matters**: B waits for the next poll or sweep, up to 10 minutes. The comment on line 35 says it runs again, which is not true here.
**Suggested fix**: Keep the flag per payment and recheck every open link, or loop over the flagged links.

### 🟡 Completing a payment is not one step, `app/Services/Ziina/ZiinaChargeResolver.php:124`
**Problem**: The payment is saved as completed first. The link's `paid` mark, the email and the attempt row follow separately. If the process stops in between, a later check does nothing (lines 128 to 138): no email, no attempt row, and the link is looked up forever. With the sync queue, an email error on line 141 also skips the attempt row and gives the client a 500.
**Why it matters**: Rare, but the admin log would miss the successful payment.
**Suggested fix**: Save the payment and the link's mark in the same transaction, write the attempt row next, and send the email last, after the response, as Dodo and Paddle do.

### 🟡 Staff cannot see why a link was not created, `app/Http/Controllers/ZiinaPaymentController.php:135`
**Problem**: Only the exception class is logged. Ziina's HTTP status and error `code` are dropped, although the spec says the code is kept for staff.
**Why it matters**: A bad key, an amount under the minimum (the GBP minimum is not confirmed) and a Ziina outage all look the same.
**Suggested fix**: Log the HTTP status and Ziina's short error code, never the full reply.

### 🟡 `ZIINA_API_KEY` should not be in the example file, `.env.example:118`
**Problem**: The spec says no new env values, and the app never reads this one.
**Why it matters**: Someone may put a key that can send money out in plain text on a server, for no benefit.
**Suggested fix**: Remove the line.

### 🟡 A leaked key cannot be replaced quickly, `app/Models/ZiinaAccount.php:44`
**Problem**: The key is locked while any link is open or under 72 hours old. A busy account always has such a link, so staff must switch the account off and wait at least 3 days.
**Why it matters**: This key can move money out, and changing it is the first step after a leak. The code matches AC-1, so this is a question about the spec.
**Suggested fix**: Decide on an emergency path, such as an admin override with a clear warning. At least write down the steps, including cancelling the key at Ziina.

### 🟡 The project guides still say thirteen providers, `AGENTS.md:41`
**Problem**: `AGENTS.md`, the parity skill, the parity agent, the pay pages `AGENTS.md` and the payment attempts `AGENTS.md` do not mention Ziina. The spec says they should.
**Why it matters**: Later parity checks will skip Ziina.
**Suggested fix**: Run `/sync` before merge.

## Nits

- ⚪ `resources/js/pages/ClientPayment/PayZiina.vue:48`, comments still say "10 minutes" (also line 401) and "created at Kurv" (line 203).
- ⚪ `app/Console/Commands/RegisterZiinaWebhook.php:54`, after a timeout Ziina may already have the new secret, so tell staff to run the command again.
- ⚪ `app/Models/Payment.php:20`, `ziina_intent_id` is mass assignable, though only the resolver should set it.
- ⚪ `resources/js/pages/admin/ziina-accounts/Edit.vue:25`, `has_api_key` is in the type but the server never sends it.
- ⚪ `resources/js/components/dashboard/DashboardFilters.vue:232`, wrong indentation.
- ⚪ `app/Services/Central/Attempts/SharedLogMapper.php:9`, the comment's provider list does not include Ziina.
- ⚪ `.claude/settings.json:15`, turns on a Paddle plugin and reformats the file, which is not part of this work.

## Strengths

- Only one class writes the status, with a guarded update and an exact amount and currency match. A webhook or return address alone can never complete a payment.
- Each link has its own row, so a late payment on an old link is still matched, and a second payment raises an alert.
- Edit and delete check again under the same lock as checkout, so a link cannot be made in between.
- The API key is encrypted, hidden, not mass assignable and never logged. The client class has no transfer or refund method.
- Provider coverage is good: forms, filters, badge, dashboard, export, user slots, central API and portal all include Ziina.

## Test coverage

Covered: creating and reusing a link, a failed lookup, a cancelled link, consent, completing once, wrong amount, a failed try, a test link in real mode, a deleted payment, the sweep, the webhook signature, the register command, the key lock, the delete lock, the USD minimum and the PKR refusal.

Not covered: see the third Major finding.

Other checks: Pint passes on the new Ziina PHP files I checked. The type check reports no errors in Ziina, payment or user files. It does report errors elsewhere, such as the Viva edit page and `ssr.ts`.

Still open before live, as the spec says: the real webhook body and signature, what happens to a `failed` link, a declined card, and the GBP minimum.
