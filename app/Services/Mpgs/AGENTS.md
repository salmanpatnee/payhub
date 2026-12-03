# MPGS (Mastercard Gateway, Hosted Session)

## Overview

Code for the MPGS provider, shown to staff as "Online Bank" on the payment page. Card fields are gateway hosted frames and 3DS runs on the pay page. MPGS has its own attempt table, `mpgs_charge_attempts` (status `prepared`, `pending`, `approved`, `declined`, `hard_error` or `abandoned`). Spec: `docs/specs/0005-mpgs-hosted-session-provider/`. The provider rules are in the root `AGENTS.md` under Payment providers.

## Key files

| File | Owns |
|---|---|
| `MpgsClient.php` | Every gateway request and the only place that knows request fields. Never throws on a non 2xx reply, so callers can classify it |
| `MpgsChargeClassifier.php` | Turns a reply into `approved`, `declined`, `hard_error` or `unknown`. Approved is narrow: success, captured, exact amount and currency |
| `MpgsOrderLookup.php` | Read only lookup: finds the attempt's PAY transaction by the id PayHub issued, never "the last one" |
| `MpgsChargeResolver.php` | The only writer of payment status and of the attempt's final state |
| `MpgsStaleAttemptSweep.php` | Runs every 10 minutes: re checks stale `pending` attempts, expires old `prepared` ones, re checks given up attempts for 48 hours |
| `MpgsAttemptOutcomeLookup.php` | Saves why an attempt ended (3DS result, gateway code). Never changes status |

Jobs live in `app/Jobs`: `ResolveMpgsChargeAttempt`, `RecoverAbandonedMpgsAttempt`, `RecordMpgsAttemptOutcome`.

## Conventions

- Status only changes through `MpgsChargeResolver`. The webhook body is never trusted: it only triggers a lookup.
- A lookup never sends a charge. Only `MpgsPaymentController::pay` sends PAY, behind a per payment lock.
- Only the newest `prepared` session is usable. Opening the pay page again retires older sessions as `abandoned` with the reason `superseded by newer session`.
- Amounts are compared in minor units through `MpgsAmount`.

## Gotchas

- **Replies are ISO-8859-1, not UTF-8.** MPGS answers with `application/json;charset=ISO-8859-1`. A payer name with an accent (for example "Efrén") is not valid UTF-8, so a plain JSON decode returns nothing. `MpgsClient::decode()` retries as Latin 1. Without it, a charged payment stayed pending (PRISM-001177, 2026-11-30).
- **Production uses the sync queue, so jobs never retry.** `ResolveMpgsChargeAttempt` runs once, inline, and its `backoff` delays are ignored. If it finds nothing it goes straight to `failed()`, which marks the attempt `abandoned` with the reason `could not confirm with the gateway`. `RecoverAbandonedMpgsAttempt` then looks again from the sweep, and completes the payment only on an approved result.
- An attempt abandoned with no reason, or with `superseded by newer session`, is not re checked. If a client says they paid, search the MPGS portal by order id (`{payment id}-{sequence}`) and compare with the attempt.
- Order lookups return 400 for an order that was never created. That is normal for sessions that never reached the card step.

## Related specs

- [0005 MPGS hosted session provider](../../../docs/specs/0005-mpgs-hosted-session-provider/index.md)
