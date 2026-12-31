<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Http\Requests\StorePaymentConsentRequest;
use App\Jobs\ResolveCloverChargeAttempt;
use App\Jobs\ResolveWorldpayPayment;
use App\Models\Brand;
use App\Models\CloverChargeAttempt;
use App\Models\Payment;
use App\Models\WorldpayPageReturn;
use App\Services\Authorizenet\AuthorizenetInvoiceLookup;
use App\Services\Clover\CloverChargeClassifier;
use App\Services\Clover\CloverChargeResolver;
use App\Services\Clover\CloverClient;
use App\Services\Nmi\NmiChargeResolver;
use App\Services\PaymentAttempts\PaymentAttemptLogger;
use App\Services\Revolut\RevolutClient;
use App\Services\Viva\VivaClient;
use App\Services\Worldpay\WorldpayChargeResolver;
use App\Services\Worldpay\WorldpaySentry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Sentry\Breadcrumb;
use Square\Environments;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\Payments\Requests\CreatePaymentRequest;
use Square\SquareClient;
use Square\Types\Money;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

class ClientPaymentController extends Controller
{
    public function show(Request $request, Payment $payment, ?string $ref = null): Response|RedirectResponse
    {
        $payment->loadMissing('brand');

        // Whop, Kurv, NMI, Worldpay, Dodo and Paddle: a webhook or lookup that lands before the client returns sends them to Success, ahead of the guard below.
        if (in_array($payment->provider, [PaymentProvider::Whop, PaymentProvider::Kurv, PaymentProvider::Nmi, PaymentProvider::Worldpay, PaymentProvider::Dodo, PaymentProvider::Paddle, PaymentProvider::Ziina], true) && $payment->status === 'completed') {
            return redirect()->route('pay.success', $payment);
        }

        // D-03 + D-12: Guard check BEFORE any provider call.
        // failed is allowed through so a declined card can be retried — the per-provider
        // reuse logic below handles confirmable vs terminal states.
        if (! in_array($payment->status, ['pending', 'failed'])) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        // PKR is only ever valid on MPGS (CurrencySupportResolver); never hand a PKR
        // record to another provider's pay flow, even if one slipped into the table.
        abort_if($payment->currency === 'pkr' && $payment->provider !== PaymentProvider::Mpgs, 404);

        return match ($payment->provider) {
            PaymentProvider::Revolut => $this->showRevolut($payment),
            PaymentProvider::Square => $this->showSquare($payment),
            PaymentProvider::Viva => $this->showViva($payment),
            PaymentProvider::Clover => $this->showClover($payment),
            PaymentProvider::Mpgs => $this->showMpgs($payment),
            PaymentProvider::Authorizenet => $this->showAuthorizenet($payment),
            PaymentProvider::Whop => $this->showWhop($request, $payment),
            PaymentProvider::Kurv => $this->showKurv($request, $payment),
            PaymentProvider::Nmi => $this->showNmi($payment),
            PaymentProvider::Worldpay => $this->showWorldpay($request, $payment),
            PaymentProvider::Dodo => $this->showDodo($request, $payment),
            PaymentProvider::Paddle => $this->showPaddle($payment),
            PaymentProvider::Ziina => $this->showZiina($request, $payment),
            default => $this->showStripe($payment),
        };
    }

    /**
     * MPGS Hosted Session: the card fields are embedded on this page
     * (MpgsPaymentForm.vue). The session id is NOT in these props — the browser
     * fetches it from MpgsPaymentController::session() after load.
     */
    private function showMpgs(Payment $payment): Response
    {
        $payment->loadMissing('mpgsAccount');

        abort_unless($payment->mpgsAccount?->is_active, 404);

        return Inertia::render('ClientPayment/PayMpgs', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'mpgsAccount' => [
                'gateway_host' => $payment->mpgsAccount->gatewayHost(),
                'merchant_id' => $payment->mpgsAccount->merchant_id,
                'api_version' => $payment->mpgsAccount->api_version,
            ],
            'lockedUntil' => $payment->isCardLocked() ? $payment->card_locked_until->toIso8601String() : null,
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Authorize.net Accept.js: PayHub's own card form (AuthorizenetCardForm.vue). The api login
     * id and public client key are public identifiers; the transaction key never leaves the server.
     */
    private function showAuthorizenet(Payment $payment): Response|RedirectResponse
    {
        $payment->loadMissing('authorizenetAccount');

        $account = $payment->authorizenetAccount;

        // No public client key means Accept.js cannot run: treat the account as unavailable.
        // A deactivated account still shows the page, so shared links open; the charge is refused.
        abort_unless($account?->public_client_key, 404);

        // A returning client whose payment finished at the gateway sees the right page at once.
        app(AuthorizenetInvoiceLookup::class)->lookup($payment);
        $payment->refresh();

        if ($payment->status === 'completed') {
            return redirect()->route('pay.success', $payment);
        }

        return Inertia::render('ClientPayment/PayAuthorizenet', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'authorizenetAccount' => [
                'api_login_id' => $account->api_login_id,
                'public_client_key' => $account->public_client_key,
                'script_url' => config("services.authorizenet.hosts.{$account->environment->value}.script").'/v1/Accept.js',
            ],
            // A held charge has a transaction id but is not completed: the page must not show the form again.
            'held' => $payment->authorizenet_transaction_id !== null,
            'lockedUntil' => $payment->isCardLocked() ? $payment->card_locked_until->toIso8601String() : null,
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Dodo hosted checkout (spec 0017, AC-5, AC-9). The API key, the saved checkout URL and the session id
     * are NOT in these props: the browser only gets the URL from DodoPaymentController::checkout() after
     * consent and a click on Pay now. The return word is display only and never decides a status.
     */
    private function showDodo(Request $request, Payment $payment): Response
    {
        $payment->loadMissing('dodoAccount');

        $hasSession = $payment->dodo_session_id !== null;
        $account = $payment->dodoAccount;

        // A payment with a session always shows the waiting state, even if the account was switched off or the
        // payment passed its own expiry, because the client may have just paid and the webhook is on its way.
        // Without a session an inactive account or an expired payment is unavailable.
        if (! $hasSession && ($account === null || ! $account->is_active || ($payment->expires_at !== null && $payment->expires_at->isPast()))) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        $status = $request->query('status');
        $returnStatus = is_string($status) && $status !== ''
            ? ($status === 'succeeded' ? 'succeeded' : 'failed')
            : null;

        return Inertia::render('ClientPayment/PayDodo', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'hasConsent' => $payment->consents()->exists(),
            'hasSession' => $hasSession,
            // Spec 0018, AC-2: which front end to draw, and the SDK mode (test or live). Never secrets.
            'checkoutMode' => $account?->checkout_mode === 'embed' ? 'embed' : 'redirect',
            'dodoEnvironment' => $account?->environment === 'live_mode' ? 'live' : 'test',
            // Display only: payment_id and email in the return query are ignored. Never changes status.
            'returnStatus' => $returnStatus,
        ]);
    }

    /**
     * Paddle inline checkout (spec 0019, AC-5, AC-9). The API key, webhook secret and transaction id are NOT in
     * these props: the browser gets the transaction id and the public client token from
     * PaddlePaymentController::checkout() after consent. The prefilled email and country are the client's own.
     */
    private function showPaddle(Payment $payment): Response
    {
        $payment->loadMissing('paddleAccount');

        $hasTransaction = $payment->paddle_transaction_id !== null;
        $account = $payment->paddleAccount;

        // A payment with a transaction always shows the frame or the waiting state, even if the account was switched
        // off or the payment passed its own expiry, because the client may have just paid and the webhook is on its
        // way. Without a transaction an inactive account or an expired payment is unavailable.
        if ($payment->status !== 'pending' || (! $hasTransaction && ($account === null || ! $account->is_active || ($payment->expires_at !== null && $payment->expires_at->isPast())))) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        $country = is_string($payment->country) && preg_match('/^[A-Za-z]{2}$/', $payment->country) === 1
            ? strtoupper($payment->country)
            : null;

        return Inertia::render('ClientPayment/PayPaddle', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'hasConsent' => $payment->consents()->exists(),
            'hasTransaction' => $hasTransaction,
            // Prefilled in the frame and locked there (allowLogout is false). Name is not prefilled: Paddle.js cannot.
            'clientEmail' => (string) $payment->client_email,
            'clientCountry' => $country,
            'frameTimeoutSeconds' => (int) config('services.paddle.frame_timeout_seconds', 30),
        ]);
    }

    /**
     * Whop Checkout (spec 0009). Card values never touch PayHub. The checkout id, purchase URL,
     * API key and webhook secret are NOT in these props: the browser gets them from
     * WhopPaymentController::checkout() after consent and a click on Pay now.
     */
    private function showWhop(Request $request, Payment $payment): Response
    {
        $payment->loadMissing('whopAccount');

        $account = $payment->whopAccount;

        // An inactive account is unavailable (an already open Whop checkout can still be paid by webhook).
        if ($account === null || ! $account->is_active) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        $embed = $account->checkout_mode === 'embed';

        return Inertia::render('ClientPayment/PayWhop', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'mode' => $account->checkout_mode,
            'environment' => $account->environment,
            'hasCheckout' => $payment->whop_checkout_configuration_id !== null,
            'hasConsent' => $payment->consents()->exists(),
            // Prefills Whop's email field (embed only); required on every Whop payment.
            'clientEmail' => $embed ? $payment->client_email : null,
            // Prefills the billing name on Whop's card form (embed only); required on every payment.
            'clientName' => $embed ? $payment->client_name : null,
            // Display only: the page never reads window.location, and this never changes status.
            'returnStatus' => $this->whopReturnStatus($request),
            'scriptHost' => $embed ? config("services.whop.hosts.{$account->environment}.script") : null,
        ]);
    }

    /**
     * Kurv hosted payment page (spec 0010, AC-4, AC-9). The API key, the saved link and the Kurv
     * request id are NOT in these props: the browser only gets the link from
     * KurvPaymentController::checkout() after consent and a click on Pay now.
     */
    private function showKurv(Request $request, Payment $payment): Response
    {
        $payment->loadMissing('kurvAccount');

        // An inactive account or a closed link is unavailable (an already open link can still be
        // paid on Kurv's side, and the sweep or callback still completes it).
        if ($payment->kurvAccount === null || ! $payment->kurvAccount->is_active || $payment->kurv_link_closed_at !== null) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        return Inertia::render('ClientPayment/PayKurv', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'hasConsent' => $payment->consents()->exists(),
            'hasLink' => $payment->kurv_request_id !== null,
            // Display only: Kurv appends other query values, which are ignored. Never changes status.
            'returnStatus' => $request->query('kurv_return') === '1' ? 'returned' : null,
        ]);
    }

    /**
     * Ziina redirect (spec 0024). The API key and the link are NOT in these props: the browser only gets the link
     * from ZiinaPaymentController::checkout() after consent and a click on Pay now. The return word is display only.
     */
    private function showZiina(Request $request, Payment $payment): Response
    {
        $payment->loadMissing('ziinaAccount');

        if ($payment->ziinaAccount === null || ! $payment->ziinaAccount->is_active) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        $returned = $request->query('ziina_return');

        return Inertia::render('ClientPayment/PayZiina', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'hasConsent' => $payment->consents()->exists(),
            'returnStatus' => in_array($returned, ['success', 'cancel', 'failure'], true) ? $returned : null,
        ]);
    }

    /**
     * Worldpay Hosted Payment Pages (spec 0014, AC-5, AC-10). The login, the page address and the
     * transaction reference are NOT in these props: the browser only gets the address from
     * WorldpayPaymentController::checkout() after consent and a click on Pay now. The return word
     * is display only and never decides a status.
     */
    private function showWorldpay(Request $request, Payment $payment): Response
    {
        $payment->loadMissing('worldpayAccount');

        // An inactive account is unavailable (a page that is already open can still be paid on
        // Worldpay's side, and the sweep or the optional webhook still completes it).
        if ($payment->worldpayAccount === null || ! $payment->worldpayAccount->is_active) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        $returnStatus = WorldpayPaymentController::returnWord($request->query('worldpay_return'));

        // Worldpay sends the client to the failure or error address when the payment did not go through. A page
        // that ended like this can reject every later try (Try, 2026-11-18), so it is closed and the next Pay now
        // makes a fresh page (up to max_pages). The word is untrusted: it only closes a page, never sets a status,
        // and Pay now looks at Worldpay again before it makes a new page, so a paid sale is never paid twice.
        if (in_array($returnStatus, ['failure', 'error'], true) && $payment->status === 'pending') {
            $payment->worldpayPages()->usable()->whereNull('closed_at')->update(['closed_at' => now()]);
        }

        if (in_array($returnStatus, WorldpayPageReturn::WORDS, true) && $payment->status === 'pending') {
            $this->recordWorldpayReturn($request, $payment, $returnStatus);
        }

        // One lookup after the response, so the page never waits for Worldpay. Shares the poll's throttle key.
        if (in_array($returnStatus, ['success', 'pending'], true)
            && $payment->status === 'pending'
            && $payment->worldpayPages()->usable()->exists()
            && Cache::add('worldpay:poll:'.$payment->id, 1, (int) config('services.worldpay.poll_lookup_seconds', 10))) {
            ResolveWorldpayPayment::dispatchAfterResponse($payment->id, WorldpayChargeResolver::SOURCE_RETURN);
        }

        return Inertia::render('ClientPayment/PayWorldpay', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'policies' => $this->policyProps(),
            'hasConsent' => $payment->consents()->exists(),
            'returnStatus' => $returnStatus,
        ]);
    }

    /**
     * Saves where Worldpay sent the client back and the error reference and text it adds to the address, so an
     * admin can see why a payment did not go through. The values come from the browser address: they are cleaned,
     * shown to admins only and never decide a status. A reload with the same values inside a minute adds nothing.
     */
    private function recordWorldpayReturn(Request $request, Payment $payment, string $word): void
    {
        $page = $payment->worldpayPages()->usable()->orderByDesc('sequence')->first();

        if ($page === null) {
            return;
        }

        $ref = WorldpayPageReturn::cleanRef($request->query('errorRefNumber'));
        // Worldpay's docs name the text `messages` (comma separated); an older SDK example names it `errors`.
        $text = WorldpayPageReturn::cleanText($request->query('messages') ?? $request->query('errors'));

        $repeat = $payment->worldpayPageReturns()
            ->where('page_id', $page->id)
            ->where('word', $word)
            ->where('error_ref', $ref)
            ->where('created_at', '>=', now()->subMinute())
            ->exists();

        if ($repeat) {
            return;
        }

        $payment->worldpayPageReturns()->create([
            'page_id' => $page->id,
            'word' => $word,
            'error_ref' => $ref,
            'error_text' => $text,
        ]);

        // The error text stays out of the log: it is free text from the address. The parameter names (never the
        // values) show what Worldpay really sends on a return.
        $queryKeys = collect(array_keys($request->query()))
            ->map(fn ($key) => mb_substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $key), 0, 40))
            ->filter(fn ($key) => $key !== '' && $key !== 'worldpay_return')
            ->unique()->take(10)->values()->all();

        // For each text parameter that arrived: its length (0 means Worldpay sent it empty). Never the value.
        $textLengths = [];

        foreach (['messages', 'errors'] as $name) {
            if ($request->query->has($name)) {
                $raw = $request->query($name);
                $textLengths[$name] = is_array($raw) ? count($raw) : mb_strlen((string) $raw);
            }
        }

        Log::info('Worldpay client returned', [
            'payment_id' => $payment->id,
            'page_id' => $page->id,
            'word' => $word,
            'error_ref' => $ref,
            'query_keys' => $queryKeys,
            'text_lengths' => $textLengths,
            'text_saved' => $text !== null,
        ]);

        // A failed or errored return goes to Sentry, at most once per payment every 10 minutes so a reload or a
        // forged address cannot flood it. Grouped by word and the first reason, never by the unique reference.
        if (in_array($word, ['failure', 'error'], true) && Cache::add('worldpay:sentry:return:'.$payment->id, 1, 600)) {
            $payment->loadMissing('worldpayAccount');
            $reasonKey = $text === null
                ? 'no-reason'
                : (mb_substr((string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(explode(',', $text)[0])), 0, 60) ?: 'no-reason');

            app(WorldpaySentry::class)->capture(
                'Worldpay payment did not go through (client return)',
                [
                    'payment.provider' => 'worldpay',
                    'worldpay.return' => $word,
                    'worldpay.environment' => $payment->worldpayAccount?->environment,
                    'worldpay.account_id' => $payment->worldpay_account_id,
                ],
                [
                    'payment_id' => $payment->id,
                    'payment_uuid' => $payment->uuid,
                    'page_id' => $page->id,
                    'page_sequence' => $page->sequence,
                    'transaction_reference' => $page->transaction_reference,
                    'error_ref' => $ref,
                    'error_text' => $text,
                    // False means Worldpay shows no payment for this page: it likely failed before authorization (for example 3DS).
                    'worldpay_has_payment_row' => $page->attempts()->whereNotNull('last_event')->exists(),
                ],
                ['worldpay', 'return', $word, $reasonKey],
            );
        }
    }

    /**
     * NMI Payment Component (spec 0012, AC-5, AC-10). The public tokenization key is a public
     * identifier; the private key and webhook signing key never leave the server. The amount and
     * currency are props for display and for 3DS only: the server never reads them back from the browser.
     */
    private function showNmi(Payment $payment): Response|RedirectResponse
    {
        $payment->loadMissing('nmiAccount');

        $account = $payment->nmiAccount;

        if (! $account?->is_active) {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        // A returning client whose payment finished at NMI sees the right page at once.
        app(NmiChargeResolver::class)->resolveGuarded($payment);
        $payment->refresh();

        if ($payment->status === 'completed') {
            return redirect()->route('pay.success', $payment);
        }

        return Inertia::render('ClientPayment/PayNmi', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'nmiAccount' => [
                'tokenization_key' => $account->public_tokenization_key,
                'three_ds_enabled' => (bool) $account->three_ds_enabled,
                'google_pay_enabled' => (bool) $account->google_pay_enabled,
                'environment' => $account->environment->value,
            ],
            'clientName' => (string) $payment->client_name,
            'hasConsent' => $payment->consents()->exists(),
            // A charge that is still being confirmed: the page polls instead of showing the form.
            'confirming' => $payment->nmi_first_attempt_at !== null && Cache::has("nmi:pause:{$payment->id}"),
            'lockedUntil' => $payment->isCardLocked() ? $payment->card_locked_until->toIso8601String() : null,
            'policies' => $this->policyProps(),
        ]);
    }

    private function whopReturnStatus(Request $request): ?string
    {
        $status = $request->query('status');

        return is_string($status) && preg_match('/^[a-z_]{1,32}$/', $status) ? $status : null;
    }

    private function showStripe(Payment $payment): Response
    {
        $payment->loadMissing('stripeAccount');

        // D-01: Per-account StripeClient — NEVER Stripe::setApiKey() globally
        // secret_key auto-decrypted by Laravel encrypted cast
        // app()->make() allows test mocking via app()->bind(StripeClient::class, ...)
        $stripe = app()->make(StripeClient::class, ['config' => $payment->stripeAccount->secret_key]);

        // CR-01 fix: retrieve-and-reuse pattern — no duplicate PIs on refresh
        $pi = $this->reusableStripePaymentIntent($stripe, $payment);

        if ($pi === null) {
            $pi = $stripe->paymentIntents->create([
                'amount' => $payment->amount,   // integer cents from DB — SEC-02
                'currency' => $payment->currency, // 'usd' or 'gbp'
                'automatic_payment_methods' => ['enabled' => true], // handles 3DS automatically — CLIENT-05
                'description' => $this->buildDescription($payment),
                'metadata' => [
                    'reference_code' => $payment->formattedReferenceCode(),
                    'payment_uuid' => $payment->uuid,
                ],
            ], ['idempotency_key' => $this->stripeIdempotencyKey($payment)]);
            // D-02: Store PI ID so the webhook handler can look up the Payment
            $payment->update(['stripe_payment_intent_id' => $pi->id]);
        }

        // SEC-04: clientSecret only in Inertia props — NEVER logged, NEVER in URL
        return Inertia::render('ClientPayment/Pay', [
            'provider' => 'stripe',
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'stripeAccount' => ['publishable_key' => $payment->stripeAccount->publishable_key],
            'clientSecret' => $pi->client_secret,
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Resolve the stored PaymentIntent if it is still usable, or null if a fresh one
     * must be created. A PI is unusable when it no longer exists on the account (the
     * payment was moved between Stripe accounts, leaving a dangling id), when it has
     * reached a terminal state, or when the payment's amount/currency has since been
     * edited — reusing a drifted PI would charge the client the pre-edit amount.
     */
    private function reusableStripePaymentIntent(StripeClient $stripe, Payment $payment): ?PaymentIntent
    {
        if (! $payment->stripe_payment_intent_id) {
            return null;
        }

        try {
            $pi = $stripe->paymentIntents->retrieve($payment->stripe_payment_intent_id);
        } catch (InvalidRequestException) {
            // PaymentIntents are scoped to the account that created them, so a 404 here
            // means the stored id belongs to a different account. Recover by creating a
            // fresh PI rather than 500ing on the client's pay page.
            Log::warning('Stale Stripe PaymentIntent — creating a fresh one', [
                'payment_uuid' => $payment->uuid,
                'stripe_account_id' => $payment->stripe_account_id,
                'stale_payment_intent_id' => $payment->stripe_payment_intent_id,
            ]);

            \Sentry\addBreadcrumb(new Breadcrumb(
                Breadcrumb::LEVEL_WARNING,
                Breadcrumb::TYPE_DEFAULT,
                'stripe',
                'Stale PaymentIntent, recreating',
                [
                    'payment_uuid' => $payment->uuid,
                    'stripe_account_id' => $payment->stripe_account_id,
                    'stale_payment_intent_id' => $payment->stripe_payment_intent_id,
                ],
            ));

            return null;
        }

        // Confirmable states: requires_payment_method, requires_confirmation, requires_action
        // Terminal states: succeeded, canceled — must create a new PI
        $confirmableStates = ['requires_payment_method', 'requires_confirmation', 'requires_action'];

        if (! in_array($pi->status, $confirmableStates)) {
            return null;
        }

        if ((int) $pi->amount !== (int) $payment->amount || $pi->currency !== $payment->currency) {
            return null;
        }

        return $pi;
    }

    /**
     * Stable across page refreshes so a reload never mints a duplicate PI, but distinct
     * once the payment moves account or its amount/currency is edited — precisely the
     * cases where a new PI is required. Keying on the uuid alone would make Stripe
     * replay the original (possibly dangling) PI for 24h.
     */
    private function stripeIdempotencyKey(Payment $payment): string
    {
        return sprintf(
            'pi-%s-%d-%s-%d',
            $payment->uuid,
            $payment->stripe_account_id,
            $payment->currency,
            $payment->amount,
        );
    }

    private function showRevolut(Payment $payment): Response
    {
        $payment->loadMissing('revolutAccount');

        // Per-account RevolutClient — mirrors the per-account StripeClient rule.
        $revolut = app()->make(RevolutClient::class, ['secretKey' => $payment->revolutAccount->secret_key]);

        // Retrieve-and-reuse: reuse an order still awaiting payment; recreate once it
        // has reached any terminal state (completed/cancelled/failed/authorised).
        $payableStates = ['pending', 'processing'];

        if ($payment->revolut_order_id) {
            $order = $revolut->retrieveOrder($payment->revolut_order_id);

            // An edit can change the amount or currency after the order was made; a
            // stale order would charge the old amount, so recreate it on any mismatch.
            $matchesPayment = (int) ($order['amount'] ?? -1) === $payment->amount
                && strtoupper((string) ($order['currency'] ?? '')) === strtoupper($payment->currency);

            if (! in_array($order['state'] ?? '', $payableStates, true) || ! $matchesPayment) {
                $order = $this->createRevolutOrder($revolut, $payment);
                $payment->update(['revolut_order_id' => $order['id']]);
            }
        } else {
            $order = $this->createRevolutOrder($revolut, $payment);
            $payment->update(['revolut_order_id' => $order['id']]);
        }

        $mode = config('services.revolut.environment', 'sandbox') === 'prod' ? 'prod' : 'sandbox';

        // SEC-04 analog: orderToken only in Inertia props — NEVER logged, NEVER in URL
        return Inertia::render('ClientPayment/PayRevolut', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'revolutAccount' => ['public_key' => $payment->revolutAccount->public_key],
            'orderToken' => $order['token'],
            'mode' => $mode,
            // Apple Pay only when this site's Apple Pay file belongs to Revolut (services.apple_pay.provider).
            'applePay' => config('services.apple_pay.provider') === 'revolut',
            // Revolut's Card Field requires a customer email + cardholder name on
            // submit. Prefill those captured at payment creation when present; the
            // customer can edit them on the page.
            'customerEmail' => $payment->client_email,
            'customerName' => $payment->client_name,
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Square embedded: no pre-charge. The Web Payments SDK tokenizes client-side and POSTs
     * the token to chargeSquare(). NEVER expose access_token to the client.
     */
    private function showSquare(Payment $payment): Response
    {
        $payment->loadMissing('squareAccount');

        return Inertia::render('ClientPayment/Pay', [
            'provider' => 'square',
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'squareAccount' => [
                'application_id' => $payment->squareAccount->application_id,
                'location_id' => $payment->squareAccount->location_id,
                'environment' => $payment->squareAccount->environment,
            ],
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Viva has no embedded card field — Smart Checkout is a hosted redirect
     * page, confirmed against Viva's own docs (no Stripe-Elements-equivalent
     * embedding option exists). Renders our own branded summary page first
     * (matching Stripe/Revolut/Square's UX shape) with an explicit "Proceed
     * to payment" action — the actual redirect to Viva happens client-side
     * from PayViva.vue after consent is recorded.
     *
     * Reuses an existing order code rather than recreating one on every visit:
     * unlike Stripe/Revolut, Viva has no confirmed cheap "retrieve order"
     * status check (see .planning/research/VIVA_PAYMENTS.md), and recreating
     * on each show() would silently break webhook correlation for a customer
     * who has an older order still open in another tab (the webhook looks up
     * the Payment by viva_order_code). Revisit this once Viva's order-expiry
     * behavior is confirmed against a live sandbox.
     */
    private function showViva(Payment $payment): Response
    {
        $payment->loadMissing('vivaAccount');

        $viva = app()->make(VivaClient::class, [
            'clientId' => $payment->vivaAccount->client_id,
            'clientSecret' => $payment->vivaAccount->client_secret,
            'merchantId' => $payment->vivaAccount->merchant_id,
            'apiKey' => $payment->vivaAccount->api_key,
            'sourceCode' => $payment->vivaAccount->source_code,
            'environment' => $payment->vivaAccount->environment,
        ]);

        $orderCode = $payment->viva_order_code;

        if (! $orderCode) {
            $order = $viva->createOrder([
                'amount' => $payment->amount,   // integer cents from DB — SEC-02, never from client
                'currencyCode' => 826,          // GBP — StorePaymentRequest already guarantees currency=gbp for Viva
                'customerTrns' => $this->buildDescription($payment),
                'merchantTrns' => $payment->formattedReferenceCode(),
                'sourceCode' => $payment->vivaAccount->source_code,
            ]);

            // Viva's own documentation and official code samples disagree on the
            // response casing (orderCode vs OrderCode) across API generations —
            // accept either rather than guessing, and fail loudly with the raw
            // response if neither is present so this never resurfaces as an
            // opaque "undefined array key" crash.
            $rawOrderCode = $order['orderCode'] ?? $order['OrderCode'] ?? null;

            if ($rawOrderCode === null) {
                throw new \RuntimeException('Viva order creation did not return an order code: '.json_encode($order));
            }

            $orderCode = (string) $rawOrderCode;

            $payment->update([
                'viva_order_code' => $orderCode,
                'viva_account_id' => $payment->vivaAccount->id,
            ]);
        }

        return Inertia::render('ClientPayment/PayViva', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'checkoutUrl' => $viva->checkoutUrl($orderCode, $payment->brand->primary_color),
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Clover Hosted Iframe: the card form is embedded directly on this page
     * (CloverPaymentForm.vue), tokenizes client-side, and POSTs the token to
     * chargeClover(). No session/redirect concept — nothing to reuse here,
     * unlike spec 0001's Hosted Checkout this replaces.
     */
    private function showClover(Payment $payment): Response
    {
        $payment->loadMissing('cloverAccount');

        return Inertia::render('ClientPayment/PayClover', [
            'payment' => $this->paymentProps($payment),
            'brand' => $this->brandProps($payment->brand),
            'cloverAccount' => [
                'merchant_id' => $payment->cloverAccount->merchant_id,
                'api_access_key' => $payment->cloverAccount->api_access_key,
                'environment' => $payment->cloverAccount->environment,
            ],
            'policies' => $this->policyProps(),
        ]);
    }

    /**
     * Create a Revolut Merchant API order from the server-side Payment record.
     * Amount is read from the DB (integer minor units) — never from the client.
     *
     * @return array<string, mixed>
     */
    private function createRevolutOrder(RevolutClient $revolut, Payment $payment): array
    {
        return $revolut->createOrder([
            'amount' => $payment->amount,                  // integer minor units — SEC-02
            'currency' => strtoupper($payment->currency),  // Revolut expects ISO 4217 (GBP/USD)
            'capture_mode' => 'automatic',                 // auto-capture → ORDER_COMPLETED is the success signal
            'description' => $this->buildDescription($payment),
            // Correlate the Revolut order with our system. For Merchant API 2024-09-01
            // the external reference + metadata live under merchant_order_data — the
            // legacy top-level merchant_order_ext_ref is ignored (blank in exports).
            // `reference` surfaces in the transactions CSV's merchant_order_ext_ref
            // column; metadata mirrors the Stripe PaymentIntent (string values, keys
            // starting with a letter).
            'merchant_order_data' => [
                'reference' => $payment->formattedReferenceCode(),
                'metadata' => [
                    'reference_code' => $payment->formattedReferenceCode(),
                    'payment_uuid' => $payment->uuid,
                ],
            ],
        ]);
    }

    /**
     * Record the customer's acceptance of the policies for the audit trail.
     * Called client-side immediately before the provider charge/confirm — there is
     * no Laravel submit round-trip for the payment itself.
     */
    public function storeConsent(StorePaymentConsentRequest $request, Payment $payment): JsonResponse
    {
        // Same guard as show(): only payable (pending/failed) payments can record consent.
        abort_unless(in_array($payment->status, ['pending', 'failed']), 422);

        $payment->consents()->create([
            'policy_versions' => collect(config('policies'))
                ->map(fn (array $policy): string => $policy['version'])
                ->all(),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'accepted_at' => now(),
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * Square embedded charge endpoint. Receives a tokenized card (source_id) and optional
     * SCA verification_token, then charges via the per-account Square client.
     *
     * The response only correlates the Square payment id — the authoritative status write
     * still comes from the payment.updated webhook (CLAUDE.md rule: never trust client charge).
     * When the call itself fails with an unclear outcome (not a clean decline), square_payment_id
     * never gets saved here — SquareStalePaymentSweep / SquareChargeResolver is the backstop.
     */
    public function chargeSquare(Request $request, Payment $payment, PaymentAttemptLogger $attemptLogger): JsonResponse
    {
        $payment->loadMissing('squareAccount');

        // Guard mirrors show(): only Square payments in a chargeable state.
        if ($payment->provider !== PaymentProvider::Square || ! in_array($payment->status, ['pending', 'failed'])) {
            return response()->json(['ok' => false, 'error' => 'This payment cannot be processed.'], 422);
        }

        // The pay page records consent before any card or wallet charge; never charge without it.
        if (! $payment->consents()->exists()) {
            return response()->json(['ok' => false, 'error' => 'This payment cannot be processed.'], 422);
        }

        $validated = $request->validate([
            'source_id' => ['required', 'string'],
            'verification_token' => ['nullable', 'string'],
        ]);

        // A prior attempt may still be in flight or unresolved: refuse a new charge until the
        // short pause clears or the sweep settles it (mirrors NMI's hasPossibleCharge guard).
        if ($this->squareChargeInFlight($payment)) {
            return response()->json(['ok' => false, 'error' => 'Your payment is still being confirmed. Please wait a moment and try again.'], 409);
        }

        $lock = Cache::lock("square-charge:{$payment->id}", 60);

        if (! $lock->get()) {
            return response()->json(['ok' => false, 'error' => 'Your payment is still being confirmed. Please wait a moment and try again.'], 409);
        }

        try {
            // Stamp before the call, unconditionally, so even a hard crash mid-request is still
            // swept by SquareStalePaymentSweep — mirrors Kurv's kurv_charge_started_at.
            $payment->update(['square_charge_started_at' => now()]);

            // Short-lived guard against an immediate retry while this call's outcome is unclear.
            // Cleared below only on a clean decline — an unclear or successful outcome leaves it
            // set, since squareChargeInFlight()'s durable checks are what govern those instead.
            Cache::put("square:pause:{$payment->id}", 1, now()->addSeconds((int) config('services.square.min_age_seconds', 120)));

            // Per-account SquareClient — NEVER a global token. app()->make() allows test mocking
            // via app()->bind(SquareClient::class, ...).
            $square = app()->make(SquareClient::class, [
                'token' => $payment->squareAccount->access_token,
                'options' => ['baseUrl' => $payment->squareAccount->environment === 'production'
                    ? Environments::Production->value
                    : Environments::Sandbox->value],
            ]);

            try {
                $response = $square->payments->create(new CreatePaymentRequest([
                    'idempotencyKey' => (string) Str::uuid(),
                    'sourceId' => $validated['source_id'],
                    'verificationToken' => $validated['verification_token'] ?? null,
                    'amountMoney' => new Money([
                        'amount' => $payment->amount,                 // integer cents from DB — SEC-02, never from client
                        'currency' => strtoupper($payment->currency), // 'USD' | 'GBP'
                    ]),
                    'locationId' => $payment->squareAccount->location_id,
                    'referenceId' => (string) $payment->formattedReferenceCode(),
                    'note' => $this->buildDescription($payment),
                ]));
            } catch (SquareApiException $e) {
                // A 4xx is Square refusing the charge (a decline): no charge happened, so it is safe
                // to retry immediately and no webhook follows, so log it here (spec 0016).
                if ($e->getStatusCode() >= 400 && $e->getStatusCode() < 500) {
                    $attemptLogger->record(PaymentProvider::Square, $payment, [
                        'http_status' => $e->getStatusCode(),
                        'errors' => array_map(fn ($error) => [
                            'code' => $error->getCode(),
                            'category' => $error->getCategory(),
                            'detail' => $error->getDetail(),
                        ], $e->getErrors()),
                    ], ['source' => 'call', 'event' => 'CREATE_PAYMENT_DECLINED']);

                    Cache::forget("square:pause:{$payment->id}");

                    // Sanitized — never surface card data, tokens, or raw processor errors.
                    return response()->json(['ok' => false, 'error' => 'Your payment could not be processed. Please check your card details and try again.'], 422);
                }

                // A 5xx is an unclear outcome, not a decline: Square may still process the charge
                // despite it. Treat it exactly like the network-error case below — log it for
                // visibility now, SquareStalePaymentSweep resolves it, and never invite a retry.
                $attemptLogger->record(PaymentProvider::Square, $payment, [
                    'message' => "Square returned a {$e->getStatusCode()} error: {$e->getMessage()}",
                ], ['source' => 'call', 'event' => 'CREATE_PAYMENT_UNCLEAR']);

                return response()->json(['ok' => false, 'error' => 'Could not reach the payment processor. Please try again.'], 502);
            } catch (SquareException $e) {
                // Unclear outcome (network error or timeout): Square may have still processed the
                // charge. Log it for visibility now — SquareStalePaymentSweep resolves it within
                // services.square.lookup_gap_seconds.
                $attemptLogger->record(PaymentProvider::Square, $payment, [
                    'message' => $e->getMessage(),
                ], ['source' => 'call', 'event' => 'CREATE_PAYMENT_UNCLEAR']);

                return response()->json(['ok' => false, 'error' => 'Could not reach the payment processor. Please try again.'], 502);
            }

            $squarePaymentId = $response->getPayment()?->getId();

            if ($squarePaymentId) {
                // Store for webhook correlation only. Do NOT set status to completed here.
                $payment->update(['square_payment_id' => $squarePaymentId]);
            }

            return response()->json(['ok' => true]);
        } finally {
            $lock->release();
        }
    }

    /**
     * True while a prior Square charge attempt on this payment is still unresolved: a short-lived
     * pause right after a call, a known payment id waiting on the webhook, or the last logged
     * attempt being an unclear outcome nothing has settled yet. Mirrors NmiPaymentController's
     * pause-key + hasPossibleCharge() pair, but reads the shared payment_attempts table since
     * Square has no dedicated attempt table of its own.
     */
    private function squareChargeInFlight(Payment $payment): bool
    {
        if (Cache::has("square:pause:{$payment->id}")) {
            return true;
        }

        if ($payment->square_payment_id !== null && $payment->status === 'pending') {
            return true;
        }

        // Diagnostic table only (spec 0016): a failure here must never block a charge attempt,
        // same guarantee PaymentAttemptLogger itself gives its callers.
        try {
            $latest = $payment->paymentAttempts()
                ->where('provider', PaymentProvider::Square->value)
                ->latest('sequence')
                ->first();
        } catch (\Throwable $e) {
            Log::warning('Square charge in-flight check could not read payment_attempts', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);

            return false;
        }

        return $latest !== null && $latest->event === 'CREATE_PAYMENT_UNCLEAR';
    }

    /**
     * Clover Hosted Iframe embedded charge endpoint. Unlike every other PayHub
     * provider, Clover documents no webhook for this integration type — the
     * synchronous response to /v1/charges IS the authoritative outcome (spec
     * 0002's Decision), classified into approved/declined/hard_error/unknown
     * and applied via the same guarded-update shape HandleSquareWebhookJob
     * and HandleStripeWebhookJob already use.
     *
     * A clover_charge_attempts row is written *before* Clover is ever called,
     * and a per-payment lock (spec 0002, Key invariants) guarantees at most one
     * attempt is ever in flight, so a double-click gets 409, never a second
     * real charge.
     */
    public function chargeClover(Request $request, Payment $payment): JsonResponse
    {
        $payment->loadMissing('cloverAccount');

        if ($payment->provider !== PaymentProvider::Clover
            || ! in_array($payment->status, ['pending', 'failed'], true)
            || ! $payment->cloverAccount
            || ! $payment->cloverAccount->is_active) {
            return response()->json(['error' => 'This payment cannot be processed.'], 422);
        }

        $validated = $request->validate([
            'token' => ['required', 'string'],
        ]);

        $lock = Cache::lock("clover-charge-attempt:{$payment->id}", 30);

        if (! $lock->get()) {
            return response()->json(['error' => 'A charge attempt is already in progress for this payment. Please wait a moment.'], 409);
        }

        try {
            // Clover's external_reference_id caps at 12 characters (confirmed against
            // Clover's own docs) — a full UUID (36 chars) fails Clover's own request
            // validation with "invalid_request_error" before the card is ever looked
            // at, which PayHub's classifier then (also wrongly) read as a decline. A
            // short alphanumeric key satisfies the same field sent as both Clover's
            // idempotency key and its external_reference_id (spec 0002's design).
            $idempotencyKey = Str::random(12);

            // Written before Clover is ever called — a durable local record even if
            // the call times out, errors, or returns something PayHub can't classify.
            $attempt = CloverChargeAttempt::create([
                'payment_id' => $payment->id,
                'idempotency_key' => $idempotencyKey,
                'status' => 'pending',
            ]);

            $clover = app()->make(CloverClient::class, [
                'merchantId' => $payment->cloverAccount->merchant_id,
                'privateToken' => $payment->cloverAccount->private_token,
                'environment' => $payment->cloverAccount->environment,
            ]);

            try {
                $result = $clover->createCharge(
                    $idempotencyKey,
                    $idempotencyKey,
                    $validated['token'],
                    $payment->amount,
                    $payment->currency,
                    [
                        'reference_code' => $payment->formattedReferenceCode(),
                        'payment_uuid' => $payment->uuid,
                    ],
                    $payment->formattedReferenceCode(),
                );
                $body = $result['body'];
                $classification = CloverChargeClassifier::classify($result['status'], $body, $payment->amount, $payment->currency);

                // POST /v1/charges never returns "order" (confirmed live,
                // 2026-09-18) — only a follow-up GET does. One extra read, only
                // for an approved charge, so clover_payment_id (the CSV
                // export's/dashboard's "Provider Reference") is the value the
                // engineer confirmed is actually searchable in Clover's own
                // merchant dashboard, not the API-internal charge id.
                if ($classification === 'approved' && ! isset($body['order']) && isset($body['id'])) {
                    $orderId = $this->fetchCloverOrderId($clover, (string) $body['id'], $attempt->id);

                    if ($orderId !== null) {
                        $body['order'] = $orderId;
                    }
                }

                if ($classification === 'approved' && isset($body['order'])) {
                    $this->noteCloverOrder($clover, (string) $body['order'], $payment, $attempt->id);
                }
            } catch (\Throwable $e) {
                // Timeout, connection error, or any other transport failure before a
                // classifiable response ever arrived — resolved later by the job.
                Log::warning('Clover charge transport failure', [
                    'attempt_id' => $attempt->id,
                    'payment_uuid' => $payment->uuid,
                    'error' => $e->getMessage(),
                ]);
                $body = [];
                $classification = 'unknown';
            }

            app(CloverChargeResolver::class)->resolve($attempt, $classification, $body);
        } finally {
            $lock->release();
        }

        if ($classification === 'unknown') {
            ResolveCloverChargeAttempt::dispatch($attempt->id)->delay(now()->addSeconds(15));
        }

        if ($classification === 'hard_error') {
            return response()->json(['error' => 'Could not reach the payment processor. Please try again.'], 502);
        }

        return response()->json([
            'outcome' => $classification, // approved | declined | unknown
            'message' => match ($classification) {
                'approved' => 'Your payment was successful.',
                'declined' => 'Your card was declined. Please try a different card.',
                default => 'We could not confirm your payment yet.',
            },
        ]);
    }

    /**
     * Best-effort only: the payment is already approved by the time this runs,
     * so a failure here must never break the response — it only leaves
     * clover_payment_id as the charge id instead of the order id.
     */
    private function fetchCloverOrderId(CloverClient $clover, string $chargeId, int $attemptId): ?string
    {
        try {
            $order = $clover->getCharge($chargeId)['body']['order'] ?? null;

            return $order !== null ? (string) $order : null;
        } catch (\Throwable $e) {
            Log::warning('Could not fetch clover order id for cross-checking', [
                'attempt_id' => $attemptId,
                'charge_id' => $chargeId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Best-effort only, like fetchCloverOrderId(): writes the reference code
     * onto the Clover order so it shows in Clover's merchant dashboard. A
     * failure (e.g. a token without order-write permission) is logged and
     * never affects the already-approved payment.
     */
    private function noteCloverOrder(CloverClient $clover, string $orderId, Payment $payment, int $attemptId): void
    {
        try {
            $clover->updateOrderNote($orderId, $payment->formattedReferenceCode());
        } catch (\Throwable $e) {
            Log::warning('Could not write reference code to clover order note', [
                'attempt_id' => $attemptId,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Polled by the client only while the latest Clover charge attempt is
     * unresolved (AC-9) — read-only, Payment.status is the single source of
     * truth here.
     */
    public function cloverStatus(Payment $payment): JsonResponse
    {
        abort_unless($payment->provider === PaymentProvider::Clover, 404);

        return response()->json(['status' => $payment->status]);
    }

    public function success(Payment $payment): Response|RedirectResponse
    {
        // D-04: Stripe redirects with ?redirect_status=succeeded on success.
        // SEC-04: Only read redirect_status — discard payment_intent_client_secret query param entirely.
        // Revolut's Card Field and Square's embedded charge complete via a callback (no redirect
        // param), so the redirect_status gate applies to Stripe only; truth still comes from the
        // webhook either way.
        if ($payment->provider === PaymentProvider::Stripe && request('redirect_status') !== 'succeeded') {
            return redirect()->route('pay.failed', $payment->uuid);
        }

        // Viva's exact return query param names are unconfirmed against a live
        // sandbox (see .planning/research/VIVA_PAYMENTS.md) — intentionally no
        // fast-fail query-param check here yet, to avoid guessing a wrong param
        // name and incorrectly redirecting every real Viva success to /failed.
        // The status === 'cancelled' guard below still applies regardless, and
        // the authoritative status write remains webhook-only either way.

        $payment->loadMissing(['brand', 'stripeAccount', 'revolutAccount', 'squareAccount', 'vivaAccount', 'cloverAccount', 'mpgsAccount', 'authorizenetAccount', 'whopAccount', 'kurvAccount', 'dodoAccount', 'paddleAccount', 'ziinaAccount']);

        // CR-02 fix: block cancelled payments from showing success via crafted URLs.
        // failed is intentionally excluded: after a retry Stripe redirects before the webhook fires,
        // so status is still 'failed' at this instant — the webhook sets it to 'completed' shortly after.
        if ($payment->status === 'cancelled') {
            return Inertia::render('ClientPayment/Unavailable', [
                'status' => $payment->status,
                'payment' => $this->paymentProps($payment),
                'brand' => $this->brandProps($payment->brand),
                'provider' => $payment->provider->value,
            ]);
        }

        return Inertia::render('ClientPayment/Success', [
            'payment' => [
                ...$this->paymentProps($payment),
                'client_name' => $payment->client_name,
                'client_email' => $payment->client_email,
                // The page is the proof of payment, so it always shows a date: when the webhook
                // has not written paid_at yet, use now (same day as the payment in practice).
                'paid_at' => ($payment->paid_at ?? now())->toIso8601String(),
                'provider_label' => $payment->provider->label(),
            ],
            'brand' => $this->brandProps($payment->brand),
            'provider' => $payment->provider->value,
        ]);
    }

    /**
     * Generic Viva Smart Checkout return endpoints — see the routes/web.php comment
     * for why these can't be per-payment URLs. `s` is Viva's order code query param,
     * which we already store as `viva_order_code` for webhook correlation.
     */
    public function vivaReturnSuccess(Request $request): RedirectResponse
    {
        $payment = Payment::where('viva_order_code', $request->query('s'))->firstOrFail();

        return redirect()->route('pay.success', $payment);
    }

    public function vivaReturnFailed(Request $request): RedirectResponse
    {
        $payment = Payment::where('viva_order_code', $request->query('s'))->firstOrFail();

        return redirect()->route('pay.failed', $payment);
    }

    public function failed(Payment $payment): Response
    {
        $payment->loadMissing('brand');

        return Inertia::render('ClientPayment/Failed', [
            'payment' => [
                'uuid' => $payment->uuid,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
            ],
            'brand' => $this->brandProps($payment->brand),
            'provider' => $payment->provider->value,
        ]);
    }

    private function buildDescription(Payment $payment): string
    {
        return 'Reference code for this order is: '.$payment->formattedReferenceCode();
    }

    /**
     * Policies for the consent UI. The PDF is no longer surfaced — instead the
     * versioned Markdown in resources/policies is rendered to HTML and shown in
     * an in-app modal. Render is cached per version (content only changes on a
     * version bump).
     *
     * @return array<int, array{key: string, title: string, version: string, html: string}>
     */
    private function policyProps(): array
    {
        $policies = config('policies');

        // One cache read for all policies instead of one query per policy (N+1 on the database cache store).
        $cacheKeys = collect($policies)
            ->mapWithKeys(fn (array $policy, string $key): array => [$key => "policy.html.{$key}.{$policy['version']}"])
            ->all();
        $cached = cache()->many(array_values($cacheKeys));

        return collect($policies)
            ->map(fn (array $policy, string $key): array => [
                'key' => $key,
                'title' => $policy['title'],
                'version' => $policy['version'],
                'html' => $cached[$cacheKeys[$key]] ?? $this->renderPolicyHtml($key, $cacheKeys[$key]),
            ])
            ->values()
            ->all();
    }

    private function renderPolicyHtml(string $key, string $cacheKey): string
    {
        $html = Str::markdown((string) file_get_contents(resource_path("policies/{$key}.md")));

        cache()->forever($cacheKey, $html);

        return $html;
    }

    private function brandProps(Brand $brand): array
    {
        return [
            'name' => $brand->name,
            'slug' => $brand->slug,
            'logo_url' => $brand->logo_path ? asset('storage/'.$brand->logo_path) : null,
            'primary_color' => $brand->primary_color,
            'secondary_color' => $brand->secondary_color,
        ];
    }

    private function paymentProps(Payment $payment): array
    {
        return [
            'uuid' => $payment->uuid,
            'reference_code' => $payment->formattedReferenceCode(),
            'amount' => $payment->amount,   // integer cents
            'currency' => $payment->currency, // 'usd' or 'gbp'
            'service' => $payment->service,  // nullable
            'package' => $payment->package,  // nullable — D-07: show package on pay page
            // client_name, client_email, note intentionally excluded — D-07
        ];
    }
}
