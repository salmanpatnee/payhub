# Client pay pages

## Overview

The public pages a client sees when they open a payment link (`/pay/{payment}`). `ClientPaymentController::show` picks one page per provider with a `match` on `$payment->provider`, and the result pages (`Success`, `Failed`, `Unavailable`) are shared by every provider.

## Key files

| File | Owns |
|---|---|
| `Pay.vue` | Stripe and Square (rendered with a `provider` prop; Square form in `SquarePaymentForm.vue`) |
| `PayRevolut.vue`, `PayViva.vue` | Revolut and Viva pay pages |
| `PayClover.vue` + `CloverPaymentForm.vue` | Clover pay page and its card form |
| `PayMpgs.vue` + `MpgsPaymentForm.vue` | MPGS hosted session fields and the 3DS step |
| `PayAuthorizenet.vue` + `AuthorizenetCardForm.vue` | Authorize.net, PayHub's own card inputs plus Accept.js (`@/lib/acceptjs`, `@/lib/card`) |
| `PayWhop.vue` | Whop: embed (`@whop/elements` checkout mounted on load) or redirect (Pay now), waiting state, polling |
| `PayKurv.vue` | Kurv: consent, then Pay now redirects to Kurv's hosted page; after return, a waiting state that polls `/pay/{uuid}/kurv/status` |
| `PayDodo.vue` | Dodo: consent, then Pay now redirects to Dodo's hosted checkout (or, on an embed account, Dodo's inline frame mounts on the page, see `@/lib/dodoEmbed`); after return, a waiting state that polls `/pay/{uuid}/dodo/status` until the webhook completes the payment |
| `PayNmi.vue` + `NmiPaymentForm.vue` | NMI Payment Component (card, Google Pay), 3DS step, unclear outcome waiting state that polls `/pay/{uuid}/nmi/status` |
| `PayPaddle.vue` | Paddle: consent, then Paddle.js inline frame (`@/lib/paddleEmbed`) mounts on the same transaction; after `checkout.completed` a waiting state polls `/pay/{uuid}/paddle/status` until the webhook completes the payment. A 422 with an existing transaction also starts the waiting state; a non pending payment shows Unavailable |
| `PayWorldpay.vue` | Worldpay: consent, then Pay now redirects to Worldpay's hosted page; after return, a confirming state that polls `/pay/{uuid}/worldpay/status` |
| `PayZiina.vue` | Ziina: consent, then Pay now redirects to Ziina's page; after return, a waiting state polls `/pay/{uuid}/ziina/status` for 2 minutes, then "Check again" starts a new wait. A cancelled or failed return shows a fixed message and Pay now |
| `CardLockedNotice.vue` | "Payment paused, contact your representative" notice (MPGS and Authorize.net) |
| `Success.vue`, `Failed.vue`, `Unavailable.vue` | Shared result pages |

## Conventions

- Every pay page records the client's consent (`storeConsent`) before any card data is sent; the Terms, Refund and Privacy policies open in a read only dialog. `Pay.vue` owns the consent box for both Stripe and Square and passes `recordConsent` into `SquarePaymentForm`.
- Wallet buttons (Square: Apple Pay, Google Pay, Cash App Pay; Revolut: Google Pay, Revolut Pay) are faded while the consent box is unticked. Apple Pay and Google Pay must open their sheet straight from the click, so Square tokenizes first and records consent before the charge; Revolut records it in `createOrder`. A wallet that cannot start stays hidden and the card form still works. Wallet failures show fixed text only.
- Amount, currency and account always come from page props built on the server; nothing a page sends decides them.
- Show the client only fixed messages. Gateway error text never reaches the page.
- Pages whose status comes from a charge reply (Clover, MPGS, Authorize.net) poll their status endpoint every 3 seconds after a held or unclear result instead of showing the form again. Authorize.net stops showing the waiting message after 10 minutes of visible time.
- `PayDodo.vue` never trusts Dodo's return `status` query: it only shows "We are confirming your payment" and polls `/pay/{uuid}/dodo/status` until the webhook completes the payment. A cancelled or failed return shows a fixed message and keeps Pay now working. A client who comes back with no `status` (Back button, reopened link) sees Pay now plus a "do not pay twice" note and a "Check my payment" button; the waiting state starts only after a paid return, a saved wait or a `{state:'waiting'}` checkout answer
- `PayDodo.vue` embed mode: consent is recorded and the checkout session created before the frame mounts, and the consent box locks once it is up. Frame events are hints only (the webhook decides). The frame counts as ready on `checkout.form_ready` or the first `checkout.breakdown` (Dodo never sent form_ready on staging); after 15 seconds without either, the frame is removed, the stall is reported to `pay/{uuid}/dodo/event` and "Pay on Dodo's page instead" shows. Dodo's totals show as a display only summary; Amount due stays on `Payment.amount`. If the return loads inside the frame (`window.self !== window.top`) it shows only "Payment received, confirming".
- `PayWhop.vue` never trusts Whop's `onComplete` or the return query: it only shows "We are confirming your payment" (kept across reloads in `sessionStorage`) and polls `/pay/{uuid}/whop/status` every 3 seconds until the webhook completes the payment, giving up after 10 visible minutes. Whop text never reaches the page.
- `NmiPaymentForm.vue` reports stalls with `reportEvent` (`pay/{uuid}/nmi/event`): card fields not loaded after 15 seconds, mount failed, and 3DS failed, silent for 60 seconds or errored (with NMI's code and message). Once the 3DS step has ended (failed, timed out or errored), a late 3DS `complete` is ignored and never sends a charge. Never send card values, the token, the name or the amount in an event. A failed 3DS reloads the page (NMI's 3DS widget cannot be started twice and has no public unmount); the "could not verify" message is shown again after the reload. nmi-pay v1.1.1 never listens to Gateway.js's `error` event, so the form wraps `window.Gateway.create` before 3DS starts and stops the 3DS step at once with NMI's code and message (`three_ds_error`); a missing Gateway.js reports `GATEWAY_NOT_LOADED`.
- A JSON endpoint answering HTTP 423 means the card attempt lock is on: reload so the page shows `CardLockedNotice` (the `lockedUntil` prop).
- The page can also open from the short link `/p/{short_code}/{ref}` (`pay.short`, `pay.short.ref`); it is the same page and the same props. Every sibling call on it (consent, status, checkout, event, return URLs) still uses `/pay/{uuid}/...`, so never build those from the short code.
- Card values on the Authorize.net form live only in local refs, are never inside a `<form>`, and the wrapper carries `sentry-block`. Never put card values in Inertia form state, a URL, storage, a log or the console.
- A new provider or pay page feature must land on every pay page (see the parity rule in root `AGENTS.md`).
- `Success.vue` takes the proof screenshot (see `Proof screenshot` in root `AGENTS.md`): about 2 seconds after load it captures the whole page and uploads it, retrying on 409 while the webhook is pending. Page parts that must stay out of the picture (the do not close notice) carry `data-proof-ignore`; the capture switches off CSS animations on everything else, because the copy restarts them and comes out blank. The client never sees the word screenshot, and there is no manual retry button. The page also shows the provider and the `paid_at` date, and uses `PaymentLayout`'s `tight` prop for less top space.
- The page frame comes from the site's theme (spec 0023, `docs/agent.md` "Guest page themes"). Pages here put their content in `PaymentLayout` and never style for one theme. Pay buttons use `var(--guest-button, ...)` with `var(--guest-button-text, #fff)`; result pages put `ResultHeadline` in the `headline` slot. Check any layout change in all six themes, at 360 px too.
- The proof picture captures `[data-guest-root]` with that element's own background color, and on phones ends just below `[data-proof-end]` (else `.receipt-card`). Check the picture itself when a theme changes, not only the page.

## Gotchas

- `Pay.vue` serves two providers; check the `provider` prop before changing it.
- Revolut's `paymentRequest` draws one button for the first wallet it can use, so Apple Pay and Google Pay each get their own instance and target in `PayRevolut.vue`; with one shared button, Chrome shows only Apple Pay.
- After any change here, run `npm run build`: compiled assets in `public/build` are committed and production serves them.

_Drafted by /audit from the repo, worth a quick human pass. Edit freely: once a line stops matching this draft, later runs treat it as curated and will flag rather than overwrite it._
