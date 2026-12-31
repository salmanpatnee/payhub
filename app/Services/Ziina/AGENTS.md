# Ziina (hosted payment page by redirect)

## Overview

The fourteenth payment provider. The client pays on Ziina's page in USD or GBP, and PayHub marks a payment paid only after asking Ziina about it (a lookup). Every Ziina link is saved as a `ziina_intents` row, so a late payment on an old link is still matched. Spec: `docs/specs/0024-ziina-provider/`.

## Key files

| File | Owns |
|---|---|
| `ZiinaClient.php` | The only code that knows Ziina request fields (with `ZiinaIntentReply.php` for replies). One per account; no transfer or refund method |
| `ZiinaChargeResolver.php` | The only writer of payment status, `ziina_intent_id` and a link's `resolution` |
| `ZiinaStalePaymentSweep.php` | Runs every 10 minutes: looks up open links |
| `ZiinaSentry.php` | One Sentry alert per finding, tag `payment.provider=ziina` |
| `app/Models/ZiinaIntent.php` | The rules for a closed link and for a link still looked up |
| `app/Http/Controllers/ZiinaPaymentController.php` | Checkout (create or reuse a link) and the status poll |

The webhook is `ZiinaWebhookController` plus the `ResolveZiinaIntent` job.

## Commands

```bash
php artisan ziina:register-webhook {account?} --url=https://...   # replaces the account's only webhook address
php artisan test --filter=Ziina
```

## Conventions

- The webhook (signed with `X-Hmac-Signature`), the pay page poll and the sweep only trigger a lookup. The webhook body is never trusted for a status.
- `completed` needs the exact amount and currency of the PayHub record. This provider never sets a payment to `failed`.
- A link is closed when its status is `canceled` or `expired_failed`, or its resolution is `test_ignored`, `duplicate` or `not_payable`. While any link is open, the amount, currency, account and brand are locked and the payment cannot be deleted.
- Locks are taken in this order: `ziina:checkout:{payment}`, then `ziina:resolve:{payment}`.
- The API key can send money out of the Ziina account. It is encrypted, hidden, and never logged; neither are full replies.
- A payment completed by a test link is never sent to the sales portal.

## Gotchas

- `expired_failed` is PayHub's own mark, not a Ziina status. It is set only when a successful lookup still says `failed` at least `services.ziina.failed_close_minutes` after expiry. A failed lookup must never set it.
- Not proven yet (check on staging before live): that an expired `failed` link cannot be paid, the real webhook body, the GBP minimum, and a decline card.
- `GET /account` takes OAuth tokens only and answers an API key with 401. The key check looks up a payment that cannot exist and expects `PAYMENT_INTENT_NOT_FOUND`.
- A Ziina account has only one webhook address, so a second site sharing the key relies on the poll and the sweep.

## Related specs

- [0024 Ziina provider](../../../docs/specs/0024-ziina-provider/index.md)

_Drafted by /audit from the repo, worth a quick human pass. Edit freely: once a line stops matching this draft, later runs treat it as curated and will flag rather than overwrite it._
