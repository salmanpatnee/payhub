# Verify: Dodo embedded checkout · spec 0018 · updated 2026-12-05
_Steps derived from spec 0018 acceptance criteria. `/check verify` runs these; `/test` locks the durable ones._

## UI / manual (staging, test mode Dodo account)
- [ ] Admin: edit a Dodo account, set Checkout mode to Embed, save, reopen → select shows Embed; set back to Redirect → shows Redirect. → AC-1
- [ ] Admin: create a new Dodo account without touching the select → saved as Redirect. → AC-1
- [ ] Open a pay link for a redirect account → page looks and works as before (Pay now, redirect to Dodo); in the network tab no `dodopayments-checkout` chunk loads. → AC-2
- [ ] Open a pay link for an embed account → the consent box is ticked, consent is recorded, then Dodo's frame appears with no Pay now button. → AC-4, AC-5
- [ ] Embed page, before the frame loads: network tab shows `/consent` before `/dodo/checkout`; no session exists before consent. → AC-4
- [ ] Embed page: Dodo's footer and legal text are visible and not covered. → AC-5
- [ ] Embed page: change the tax country or ZIP in the frame → a summary (item, subtotal, tax, total with currency) appears under "Amount due"; Amount due still shows the Payment amount. → AC-6
- [ ] Embed page: the frame offers cards and Google Pay, and no Apple Pay button. → AC-3
- [ ] Embed page: once the frame is mounted, the consent box is locked. → AC-4
- [ ] Embed page, untick the consent box on a page where nothing mounted yet → no frame and the fixed consent message shows. → AC-4
- [ ] Pay with a test card in the frame → polling starts when Pay is clicked; after the webhook the page goes to the Success page. → AC-7
- [ ] After a paid return, check where Dodo loads `return_url` (top window or inside the frame). If inside the frame, the frame shows only "Payment received, confirming" and the top page still reaches Success. → AC-12
- [ ] Pay with a test card on a NEW payment (redirect account and embed account) → Dodo's "Payment Successful" screen does not show (`redirect_immediately`); the page lands on the return URL and ends on Success. If the embed frame still shows Dodo's screen, record it. → AC-7, AC-12
- [ ] Pay with a declined test card → fixed message and "Try again"; Try again mounts a fresh frame (a new session if the old one failed). Record whether the same session allows a retry. → AC-8, AC-13
- [ ] Block Dodo's script host (or throttle the network) so the frame is not ready in 15 seconds → the frame is removed, a fixed message and "Pay on Dodo's page instead" show; the button goes to the saved https checkout URL. → AC-8
- [ ] Let a session expire → fixed message and Try again. → AC-8
- [ ] Pay, and force the late path (close the tab, reopen the pay link) → the page waits for the webhook and ends on Success; no second charge. → AC-7, AC-8
- [ ] Admin payment page of a payment with a stalled frame → "Frame events" lists the event with code, message and browser. A non admin cannot see it. → AC-10
- [ ] Browser console on an embed pay page → no CSP violation. List every blocked host, then add it to `services.dodo.embed_hosts`. → AC-11, AC-13
- [ ] Test a 3DS card → the bank page opens and returns; record the result. → AC-13
- [ ] Answer the remaining Open questions in the spec and update `docs/research/dodo-payments.md`. → AC-13

## Value sourcing (one step per row of the spec table)
- [ ] `checkout_mode` on the form: send `popup` → 422. → AC-1
- [ ] `checkoutMode` prop: switch the account in the admin, reload the pay page → prop follows the account. → AC-2
- [ ] SDK `mode`: a `live_mode` account passes `live`, a `test_mode` account passes `test`. → AC-2
- [ ] `checkoutUrl`: equals the `{url}` from the checkout endpoint, and an `http://` value is refused. → AC-5
- [ ] Payment method list: embed account sends `credit, debit, google_pay`; redirect sends the original four. → AC-3
- [ ] Totals display: change the amount in the frame's tax inputs, the summary total follows Dodo while Amount due stays on `Payment.amount`. → AC-6
- [ ] Consent: reload a payment that already has consent → no second consent row is written, frame mounts. → AC-4
- [ ] Poll start: a `?status=succeeded` return starts the wait; a `?status=failed` return shows the fixed message and a fresh frame. → AC-7
- [ ] Frame event row: send text with control characters and a 16 digit number → stored without them and cut to 255. → AC-9
- [ ] Frame event row browser label: send from a phone user agent → label matches (for example "Safari on iOS, mobile"). → AC-10
- [ ] CSP: an embed page has the Dodo hosts, a redirect page and a Stripe page do not. → AC-11
- [ ] Timeouts: the frame wait is 15 s, the poll every 3 s, the give up message after 10 minutes. → AC-8, AC-7
- [ ] Admin payment page Frame events: rows match `dodo_page_events` for that payment, newest first. → AC-10

## Commands
- [ ] `php artisan migrate` → both 2026_12_05 migrations run; `checkout_mode` column and `dodo_page_events` table exist. → AC-1, AC-10
- [ ] `php artisan test --parallel --filter=Dodo` → all pass (110 on 2026-12-05). → AC-1 to AC-11, AC-14
- [ ] `php artisan test --parallel` → all pass. → AC-14
- [ ] `npx vue-tsc --noEmit` → no errors in the Dodo files. → AC-2, AC-5
- [ ] `npm run build` → builds; `public/build` committed. → AC-2
- [ ] `git diff master -- app/Http/Controllers/DodoWebhookController.php app/Jobs/HandleDodoWebhookJob.php app/Services/Dodo/DodoSessionGuard.php` → no changes. → AC-14
- [ ] `/provider-parity-check` → no new gap (no other provider touched). → AC-14

## Acceptance-criteria coverage
- AC-1 … account form and migration steps, `checkout_mode` rows, tests · AC-2 … redirect page, props, SDK mode · AC-3 … method list steps and tests
- AC-4 … consent steps · AC-5 … frame mount, footer, https URL · AC-6 … totals summary steps
- AC-7 … paid card, return and poll steps · AC-8 … timeout, decline, expiry, late success steps
- AC-9 … event cleaning and limiter (tests) · AC-10 … Frame events steps · AC-11 … CSP steps and console check
- AC-12 … return inside the frame step · AC-13 … probe steps and Open questions · AC-14 … regression commands
