# Review, feature/paddle-integration, 2026-12-14

**Reviewed by**: claude-opus-5-5 (fresh review agent; author model not stated)
**Scope**: 82 source files (public/build, lock files and Wayfinder output excluded), branch vs master (merge base fb18f9d4)
**Verdict**: Changes requested

## Summary
The branch adds Paddle as the thirteenth provider: admin account CRUD, a server-created transaction per payment, Paddle's inline frame on the pay page, a signed webhook that is the only status writer, a default payment link redirect, frame diagnostics, an expiry sweep, and the parity sweep across forms, CSV, dashboard, badges and result pages. The core money path is solid: amount and currency come only from the `Payment` record, the signature check is right, the dedupe row shares a transaction with the status write, and parity is complete. Two real problems remain. First, a payment whose Paddle transaction was already cancelled (for example by the expiry sweep) can never be deleted. Second, the pay page ignores `hasTransaction`, so a client who may have just paid sees "can no longer be used" instead of the waiting state that AC-9 requires.

## Major

### 🟠 An already cancelled Paddle transaction blocks deletion forever, `app/Services/Paddle/PaddleException.php:33-36`, `app/Http/Controllers/PaymentController.php:650-680`
**Problem**: `paddle:cancel-expired-transactions` cancels the transaction of an expired pending payment but leaves the payment `pending`. It records the cancel only in a cache key, which `destroy()` never reads. When an admin later deletes that payment, `PaddleTransactionCanceller` sends the cancel again. Paddle refuses it (an already cancelled transaction cannot change). `isNotCancellable()` lists `transaction_already_canceled` and similar codes, which map to `CONFIRMING`, so the admin sees "This payment is being confirmed by Paddle and cannot be deleted." That happens on every try.
**Why it matters**: Every expired Paddle link the sweep touches becomes impossible to delete, and the message tells the admin something false (that money is arriving). The same happens if an admin deletes a payment twice after a partial failure, or if a transaction was cancelled in Paddle's dashboard.
**Suggested fix**: Treat "already cancelled" as success. Either store the cancel on the payment (for example a `paddle_cancelled_at` column set by the sweep and the canceller, which `cancel()` checks first), or, when Paddle refuses, read the transaction (`GET /transactions/{id}`) and return `CANCELLED` if its status is `canceled`, `CONFIRMING` only if it is `paid` or `completed`, and `FAILED` otherwise. Move `transaction_already_canceled` out of the not-cancellable list either way.

### 🟠 Pay page shows "can no longer be used" when the client may have just paid (AC-9), `resources/js/pages/ClientPayment/PayPaddle.vue:354-364, 296-302`
**Problem**: `showPaddle()` deliberately renders `PayPaddle` (not Unavailable) for a payment that has a transaction, even when the account was deactivated or the payment is past `expires_at`, and it passes `hasTransaction`. The page never reads `hasTransaction`. On mount it calls `POST /paddle/checkout`, and `payable()` returns 422 for an inactive account or an expired payment. The page then shows `FIXED.unavailable`: "This payment link can no longer be used."
**Why it matters**: AC-9 says that in this case the page must show the waiting state, "never Unavailable, because the client may have just paid". A client who paid and then reloads (sessionStorage cleared, a new tab, or the email link reopened) is told the link is dead, may pay again some other way, and the page never polls, so it never moves on to Success when the webhook lands.
**Suggested fix**: When the checkout call returns 422 and `hasTransaction` is true, call `startWaiting()` instead of showing the unavailable message. The poll then sends the client to Success or Unavailable from `Payment.status`. Or have the server send a flag (for example `mustWait` when there is a transaction and the account is inactive or the payment expired) and start waiting on mount. `/check verify` should exercise this: deactivate the account after the frame has mounted once, then reload.

## Minor

### 🟡 A success for another account's payment writes no attempt row (AC-13), `app/Jobs/HandlePaddleWebhookJob.php:132-137`
**Problem**: The `wrong_account` branch returns `payment => null`, so the error log and the Sentry event happen but no attempt row is written. AC-13 lists an attempt row with the reason for this case.
**Why it matters**: The other mismatch cases do show up on the admin payment page; this one does not. The choice may be deliberate (it avoids writing to another account's payment), but it differs from the spec.
**Suggested fix**: Either write the row with `reason: wrong_account` (the payment is a real PayHub payment, so the row is useful), or record the deviation in the spec.

### 🟡 Generic API errors are reported as "being confirmed" and skip Sentry, `app/Services/Paddle/PaddleException.php:35`
**Problem**: `invalid_field` and `conflict` are in the not-cancellable list. A malformed request, or a Paddle change to the update body, becomes `CONFIRMING`. The admin is told money is arriving, and no Sentry event fires, because only `FAILED` reports to Sentry.
**Suggested fix**: Keep the list to codes that clearly mean paid, billed or completed. Send everything else to `FAILED`, so it reaches Sentry. This is the same fix area as the first Major.

### 🟡 A success for a payment that is not pending is dropped silently and logged as a success, `app/Jobs/HandlePaddleWebhookJob.php:178-188`
**Problem**: If the payment's status is anything other than `pending`, `completed` or `cancelled` (for example `failed` set by an admin, which AC-4 allows), the conditional update changes 0 rows and returns `$none` with no reason. Nothing is logged at error level, nothing goes to Sentry, and the extractor labels the attempt row "Payment completed (transaction.completed)".
**Why it matters**: Money is taken while the payment stays non-completed, and the admin view says it succeeded.
**Suggested fix**: When `$updated === 0`, re-read the status. If it is not `completed`, return a reason such as `payment_not_pending` with an error log and `PaddleSentry` capture, the same as the cancelled case.

### 🟡 An account's environment can change after it has transactions, `app/Http/Requests/Admin/UpdatePaddleAccountRequest.php:24`
**Problem**: The environment can be switched (with a matching key and token) while the account has pending payments whose sandbox transactions are saved. The checkout endpoint then returns the old transaction id with the new environment and client token, so the frame fails to mount on those payments.
**Suggested fix**: Refuse an environment change while the account has payments with a `paddle_transaction_id`, or note in the form that you should create a new account instead.

### 🟡 AGENTS.md not updated for the shipped provider, `AGENTS.md:123`
**Problem**: AGENTS.md still says "twelve providers" and "0019 ... accepted but not built", and it has no Paddle paragraph (webhook-only status, `transaction.completed` only, lock, cancel rule, CSP). The parity skill and the parity reviewer agent still list eleven or twelve providers. The spec's Follow-up expects `/sync` to do this after the build.
**Suggested fix**: Run `/sync` (or edit by hand) before the merge to master, so the next provider change checks Paddle too.

## Nits
- ⚪ `resources/js/lib/paddleEmbed.ts:59`, the `country` option and the `clientCountry` prop are now unused (email-only prefill is intended); drop them or mark them as kept for later.
- ⚪ Unrelated changes are bundled into this branch (`useAppearance.ts`, `auth/Register.vue`, `payments/Index.vue` dead code removal, `docs/deployment-cicd-shared-hosting-article.md`, `notes.md`, an older review file); fine, but they make the Paddle diff harder to audit.

## Strengths
- The webhook path is careful. `PaddleWebhookSignature` checks the timestamp window, accepts several `h1` values and uses `hash_equals`. The dedupe insert and the status update share one DB transaction. A throw gives 500 so Paddle retries. Only `transaction.completed` with the right account, exact total and currency moves `pending` to `completed`, using a conditional `where status = pending` update. Soft-deleted payments are never restored, and Sentry grouping is by reason, never by reference.
- Clean boundaries. `PaddleClient` and `PaddleWebhookPayload` are the only places that know Paddle field names. The client is built per account with retries off and explicit timeouts. Secrets are encrypted, hidden, not fillable and exposed only as `has_*` flags. CSP hosts are added only on a Paddle pay page. Provider parity (forms, agent slots, CSV, search, dashboard filters, Accounts Today, badges, result pages, the edit lock and the stale id clearing) is complete.

## Test coverage
No Pest tests by design for this feature (the user's decision); the gate is typecheck plus `/check verify`. `/check verify` should run these flows: delete after the expiry sweep (Major 1), reload on a deactivated or expired payment that has a transaction (Major 2), and a `transaction.completed` for a payment whose status is `failed`.
