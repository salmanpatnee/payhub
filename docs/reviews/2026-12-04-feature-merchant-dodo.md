# Review, feature/merchant-dodo, 2026-12-04

**Reviewed by**: claude-opus-5-5 (author on a different session/model)
**Scope**: ~74 files (43 tracked + 31 untracked, public/build excluded), branch vs master (merge base 878b482e)
**Verdict**: Changes requested

## Summary
Adds Dodo Payments as the twelfth provider: admin CRUD with encrypted, hidden, non fillable secrets; a server built checkout session per payment under a cache lock; a Standard Webhooks verified, deduplicated webhook that completes a payment only on an exact amount and currency match; shared attempt logging; and parity across forms, export, dashboard, badges and result pages. The money path is solid and well tested. The one real problem is on the client pay page: once a session exists, the page goes into a waiting state with no way to pay, so a client who opens Dodo and comes back without paying is stuck for good.

## Major

### 🟠 Pay page traps any client who started a session but did not pay, `resources/js/pages/ClientPayment/PayDodo.vue:300`
**Problem**: `onMounted` calls `startWaiting()` whenever `props.hasSession` is true. In the waiting state the Pay now button is hidden (it shows only for `ready`/`starting`, line 341). The poll returns `waiting` for every `pending` payment, so the page never leaves this state. After 10 minutes it shows `timed-out`. `startedAt` is kept in `sessionStorage` and measured by wall clock time, so "Check again" (line 406) reloads straight back into `timed-out`.
**Failure scenario**: The client ticks consent, clicks Pay now, gets to Dodo's page, then presses Back, closes the tab, or reopens the emailed link later. Dodo did not add `?status=` to the URL, so `returnStatus` is null and `hasSession` is true. The client sees "We are confirming your payment. Please do not pay again" and cannot pay. Since spec 0017 AC-8, amount, currency, account and brand are locked once a session exists, so the agent must make a new payment link. Only a client who comes back with `?status=failed` can try again. This will happen often with a hosted redirect checkout.
**Why it matters**: Lost payments and support tickets. It also does not match the convention in `ClientPayment/AGENTS.md` ("A cancelled or failed return shows a fixed message and keeps Pay now working"). `PayKurv.vue:302` waits only on a real return or a saved confirming flag, not just because a link exists. AC-9 is written too broadly here. Its aim (a deactivated account or an expired payment must not show Unavailable after a payment) is already handled on the server in `showDodo`.
**Suggested fix**: Wait only on `returnStatus === 'succeeded'` or a saved `startedAt`, like Kurv. When `hasSession` is true without either, show the "do not pay twice if you already paid" notice together with Pay now. The checkout endpoint already returns the same live URL, or `{state:'waiting'}` when the old session has a payment in flight. Handle `{state:'waiting'}` in `payNow` (today it is treated as a failure, line 267). Also make "Check again" clear `startedAt` or restart the timer. Update AC-9 to match.

## Minor

### 🟡 Lock can expire while the Dodo calls are still running, `app/Http/Controllers/DodoPaymentController.php:36`
**Problem**: The lock is held for 30 s (`lock_seconds`). Inside it, the code can do a guard read (`GET /checkouts/{id}`) and then a create (`POST /checkouts`). Each call can take up to 5 s to connect plus 15 s timeout, so about 40 s in the worst case.
**Failure scenario**: Dodo is slow. Request A's guard read and create take more than 30 s. The lock expires and request B gets it. B re-reads the payment, but A has not saved its session yet, so B sees the old expired session, reads it as FREE, and makes a second session. A and B each return a different live URL. If both are paid, money is taken twice.
**Suggested fix**: Make `lock_seconds` larger than the sum of both calls' timeouts (for example 60), or cut the timeouts so they fit under the hold.

### 🟡 Delete runs the session check without the checkout lock, `app/Http/Controllers/PaymentController.php:594`
**Problem**: `destroy` asks `DodoSessionGuard::check()` and then deletes, but does not take the `dodo:checkout:{id}` lock. A checkout can make a new session between the check and the delete.
**Failure scenario**: The old session has expired with no payment, so the check says FREE. Meanwhile the client clicks Pay now and gets a new live URL. The admin's delete then goes through. The client pays on a deleted payment, which can only be fixed by a manual refund.
**Suggested fix**: In `destroy`, take the same cache lock around the check and the delete.

### 🟡 A second success on an already completed payment is only logged, `app/Jobs/HandleDodoWebhookJob.php:163`
**Problem**: When a different `dodo_payment_id` succeeds for a payment that is already `completed`, the job writes only `Log::error`, with no Sentry event. This can happen if two sessions were paid: the lock race above, or a real Dodo session lasting longer than the 24 h fallback TTL when the reply has no `expires_at`.
**Why it matters**: Money was taken twice, but the runbook relies on Sentry alerts on `payment.provider=dodo`, so nobody is alerted.
**Suggested fix**: Call `$sentry->capture('duplicate_success', $context)` in that branch.

### 🟡 `paid_at` comes from the payment's `created_at`, not a paid time, `app/Services/Dodo/DodoWebhookPayload.php:80`
**Problem**: `paidAt()` reads `data.created_at`, then the envelope `timestamp`. For a payment that took a while (3DS, processing), `created_at` is earlier than the real paid time. This is listed as open in Follow-up, but the code quietly picks `created_at`. The timezone handling is correct (UTC is converted to `app.timezone` before the query builder writes it, and this is tested).
**Suggested fix**: Prefer the envelope `timestamp` of the `payment.succeeded` event, or a confirmed paid time field, until the staging check settles it.

### 🟡 No test for the lock (409) or for the client waiting and retry flow
**Problem**: Nothing covers a busy lock returning 409, or the waiting and retry behaviour on the page. The Major above would have been caught by a test of "session exists, no return query, page offers Pay now".
**Suggested fix**: Add a feature test for 409 (hold the lock in the test). After the fix, assert the props or page behaviour for a session with no return.

## Nits
- ⚪ `app/Http/Controllers/PaymentController.php:536`, `clearStaleProviderTransactionIds` has no `dodo_account_id` entry. This is harmless today because of the permanent lock, but it breaks the parity pattern.
- ⚪ `app/Http/Controllers/Admin/UserController.php:23`, `PaymentController.php:26`, `database/factories/PaymentFactory.php:17`, `routes/web.php:16`: `DodoAccount` and Dodo controller imports are out of alphabetical order (Pint `ordered_imports`).
- ⚪ Untracked `notes.md` and `docs/deployment-cicd-shared-hosting-article.md` are not part of this feature. Keep them out of the commit.
- ⚪ `resources/js/pages/ClientPayment/PayDodo.vue:60`, consent starts already ticked (`ref(true)`). This matches Kurv, Whop and Worldpay, so it follows the project pattern, but it is worth confirming that is the wanted consent stance.

## Strengths
- Webhook check is careful. It follows Standard Webhooks (`whsec_` prefix removed and base64 decoded, several `v1,` signatures allowed), compares with `hash_equals`, checks the timestamp is digits only and inside the window, and returns 401 until a secret is saved. The dedupe row goes in the same transaction as the status update, with `lockForUpdate`. The update is guarded with `where status = pending`. The route returns 500 on failure so Dodo retries.
- Strict amount and currency matching (integer minor units only, rejects non numeric values). Soft deleted, cancelled, wrong account and unknown payments are all handled, each with Sentry grouped by reason and attempt rows.
- Secrets stay safe. `api_key` and `webhook_secret` are encrypted, hidden and assigned explicitly. Only `has_*` flags reach Inertia, and the checkout URL and session id are kept out of the page props. The amount and product always come from the server side record.
- Provider parity is thorough. A grep finds no Worldpay or Kurv list that misses Dodo (`CurrencySupportResolver` falls back to its default, which is correct for USD/GBP).

## Test coverage
Strong. 19 checkout and page tests, 11 form, lock and delete tests, 19 webhook tests and 9 admin tests. They cover signature failures, replay, mismatch, deleted, cancelled, wrong account, job throws then retry, guard fail closed, grace period, the rate limiter, the secrets exposure check and the timezone of `paid_at`. Gaps: the 409 busy path, the client page's waiting and retry behaviour, and concurrency (lock hold vs timeouts, delete vs checkout).
