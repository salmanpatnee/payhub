# Shared payment attempt log

## Overview

One shared table, `payment_attempts`, holds a row for each verified provider outcome (succeeded, failed, cancelled) for Stripe, Revolut, Square, Viva, Whop, Clover, Dodo, Paddle and Ziina. Admins see it on the payment page (`attemptLog` prop, `PaymentAttemptLog.vue`). MPGS, Authorize.net, NMI, Kurv and Worldpay keep their own older attempt tables and are not part of this. Spec: `docs/specs/0016-unified-payment-attempt-log/`.

## Key files

| File | Owns |
|---|---|
| `PaymentAttemptLogger.php` | `record()`: picks the extractor, writes the row, handles duplicates and sequence clashes |
| `AttemptExtractor.php` | Interface: one class per provider turns its own payload into `AttemptData` (or `null` to skip) |
| `Extractors/` | The only code that knows each provider's field names for logging |
| `AttemptPayloadSanitizer.php` | Second guard that drops secret looking keys and caps depth and size |
| `config/payment_attempts.php` | Provider value to extractor class map, plus size limits |

## Conventions

- Diagnostic only. The log never changes a payment status, and `record()` never throws: any failure is caught, logged and sent to Sentry.
- Add a provider with one extractor class, one line in `config/payment_attempts.php`, and one `record()` call at the provider's trusted point (a verified webhook, or the resolver that writes the status). No new table or screen.
- Each extractor keeps an allowlist of fields. Card numbers, security codes, secrets and tokens must never reach the table.
- Rows are deduplicated by the unique `(provider, event_key)` index and numbered per payment by `(payment_id, sequence)`. A redelivered webhook must not create a second row.
- Late events are logged too, so call `record()` before the "already completed" guard in the controller or job.
- Money is stored in minor units, and `amount_reported` says whether the provider's event gave the amount.

## Gotchas

- Viva's webhook is unsigned, so its row is written only after the job re fetches the transaction from Viva.
- Dodo's row is written by `HandleDodoWebhookJob` after the signature check and before the "already completed" guard. A webhook for a soft deleted payment is still logged, through the `allow_trashed` context flag on `record()`.
- Paddle's row is written by `HandlePaddleWebhookJob` (`PaddleAttemptExtractor`) after the dedupe transaction commits, for paid, failed, canceled, adjustment and completed events, including late ones for a completed or deleted payment (`allow_trashed`). The error code is the newest payment attempt's.
- Clover has no webhook: its row is written from `CloverChargeResolver`, the one place every Clover status is written.
- Ziina's rows are written by `ZiinaChargeResolver` after a lookup, for paid, refused, failed, cancelled and expired links, including those of a soft deleted payment (`allow_trashed`).
- The five older providers are untouched on purpose. Do not move them into this table without a new spec.

## Related specs

- [0016 unified payment attempt log](../../../docs/specs/0016-unified-payment-attempt-log/index.md)

_Drafted by /audit from the repo, worth a quick human pass. Edit freely: once a line stops matching this draft, later runs treat it as curated and will flag rather than overwrite it._
