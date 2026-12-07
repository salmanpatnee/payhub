<?php

use App\Models\DodoAccount;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('dodo-checkout');
});

function dodoCheckoutPayment(array $account = [], array $payment = []): Payment
{
    $account = DodoAccount::factory()->create($account);

    return Payment::factory()->dodo()->create(array_merge([
        'status' => 'pending',
        'amount' => 1234,
        'currency' => 'usd',
        'dodo_account_id' => $account->id,
        'client_name' => 'Alice Smith',
        'country' => 'GB',
    ], $payment));
}

function giveDodoConsent(Payment $payment): void
{
    $payment->consents()->create([
        'policy_versions' => ['terms' => '1', 'refund' => '1', 'privacy' => '1'],
        'ip_address' => '127.0.0.1',
        'accepted_at' => now(),
    ]);
}

function fakeDodoSession(string $id = 'cks_1', array $extra = []): void
{
    Http::fake([
        '*/checkouts' => Http::response(array_merge(['session_id' => $id, 'checkout_url' => "https://test.checkout.dodopayments.com/session/{$id}"], $extra), 200),
    ]);
}

// ---- Creating a session (AC-6) ----

it('creates a session from the server side record and saves it', function () {
    fakeDodoSession();
    $payment = dodoCheckoutPayment();
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout", ['amount' => 1, 'currency' => 'gbp', 'product_id' => 'evil'])
        ->assertOk()
        ->assertExactJson(['url' => 'https://test.checkout.dodopayments.com/session/cks_1']);

    Http::assertSent(function ($request) use ($payment) {
        $body = $request->data();

        return str_ends_with($request->url(), '/checkouts')
            && $body['product_cart'] === [['product_id' => $payment->dodoAccount->product_id_usd, 'quantity' => 1, 'amount' => 1234]]
            && $body['billing_currency'] === 'USD'
            && $body['customer'] === ['email' => 'client@example.com', 'name' => 'Alice Smith']
            && $body['billing_address'] === ['country' => 'GB']
            && $body['minimal_address'] === true
            && $body['allowed_payment_method_types'] === ['credit', 'debit', 'apple_pay', 'google_pay']
            && $body['return_url'] === route('pay.show', $payment)
            && $body['feature_flags'] === ['redirect_immediately' => true]
            && $body['metadata'] === ['payhub_payment_uuid' => $payment->uuid, 'payhub_reference' => $payment->formattedReferenceCode()]
            && ! array_key_exists('zipcode', $body['billing_address']);
    });

    $payment->refresh();
    expect($payment->dodo_session_id)->toBe('cks_1')
        ->and($payment->dodo_checkout_url)->toContain('cks_1')
        ->and($payment->dodo_session_expires_at->isFuture())->toBeTrue()
        ->and($payment->status)->toBe('pending');
});

it('picks the GBP product for a GBP payment and omits an invalid country', function () {
    fakeDodoSession();
    $payment = dodoCheckoutPayment([], ['currency' => 'gbp', 'country' => 'XXX']);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk();

    Http::assertSent(fn ($r) => $r->data()['product_cart'][0]['product_id'] === $payment->dodoAccount->product_id_gbp
        && $r->data()['billing_currency'] === 'GBP'
        && ! array_key_exists('billing_address', $r->data()));
});

it('uses Dodo expiry when its reply carries one', function () {
    fakeDodoSession('cks_1', ['expires_at' => now()->addHours(3)->toIso8601String()]);
    $payment = dodoCheckoutPayment();
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk();

    expect($payment->fresh()->dodo_session_expires_at->diffInHours(now(), true))->toBeLessThan(4);
});

it('returns 422 with no Dodo call when there is no consent', function () {
    Http::fake();
    $payment = dodoCheckoutPayment();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(422);
    Http::assertNothingSent();
});

it('returns 422 for a non Dodo, inactive, completed or expired payment or a missing product', function () {
    Http::fake();

    $stripe = Payment::factory()->create(['status' => 'pending']);
    giveDodoConsent($stripe);
    $this->postJson("/pay/{$stripe->uuid}/dodo/checkout")->assertStatus(422);

    foreach ([
        dodoCheckoutPayment(['is_active' => false]),
        dodoCheckoutPayment([], ['status' => 'completed']),
        dodoCheckoutPayment([], ['expires_at' => now()->subMinute()]),
        dodoCheckoutPayment(['product_id_usd' => null]),
    ] as $payment) {
        giveDodoConsent($payment);
        $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(422);
    }

    Http::assertNothingSent();
});

it('answers 502 and saves nothing when Dodo fails', function () {
    Http::fake(['*/checkouts' => Http::response(['message' => 'secret detail'], 500)]);
    $payment = dodoCheckoutPayment();
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(502)->assertDontSee('secret detail');
    expect($payment->fresh()->dodo_session_id)->toBeNull();
});

// ---- Reuse and replacement (AC-7) ----

it('reuses a live session that has no payment and creates nothing at Dodo', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => null, 'payment_status' => null])]);
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://test.checkout.dodopayments.com/session/cks_old', 'dodo_session_expires_at' => now()->addHour()]);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://test.checkout.dodopayments.com/session/cks_old']);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('replaces a live session where a payment already failed, so a retry does not land on the Payment Failed page', function () {
    Http::fake([
        '*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => 'pay_failed', 'payment_status' => 'failed']),
        '*/checkouts' => Http::response(['session_id' => 'cks_new', 'checkout_url' => 'https://test.checkout.dodopayments.com/session/cks_new'], 200),
    ]);
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://test.checkout.dodopayments.com/session/cks_old', 'dodo_session_expires_at' => now()->addHour()]);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://test.checkout.dodopayments.com/session/cks_new']);

    expect($payment->fresh()->dodo_session_id)->toBe('cks_new')->and($payment->fresh()->status)->toBe('pending');
});

it('waits instead of opening a second checkout when a live session has a payment in flight', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => 'pay_1', 'payment_status' => 'processing'])]);
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://x.test/cks_old', 'dodo_session_expires_at' => now()->addHour()]);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertExactJson(['state' => 'waiting']);

    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

it('keeps the saved link when the status read fails on a live session', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response([], 500)]);
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://x.test/cks_old', 'dodo_session_expires_at' => now()->addHour()]);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://x.test/cks_old']);
});

it('treats a session as live until expiry plus the grace period', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => null, 'payment_status' => null])]);
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://x.test/cks_old', 'dodo_session_expires_at' => now()->subMinutes(5)]);
    giveDodoConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://x.test/cks_old']);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
});

function expiredDodoSession(): Payment
{
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => 'cks_old', 'dodo_checkout_url' => 'https://x.test/cks_old', 'dodo_session_expires_at' => now()->subHours(2)]);
    giveDodoConsent($payment);

    return $payment;
}

it('makes no new session when the expired one has a succeeded payment', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => 'pay_1', 'payment_status' => 'succeeded'])]);
    $payment = expiredDodoSession();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertExactJson(['state' => 'waiting']);

    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    expect($payment->fresh()->dodo_session_id)->toBe('cks_old')->and($payment->fresh()->status)->toBe('pending');
});

it('makes no new session when the expired one is processing', function () {
    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => 'pay_1', 'payment_status' => 'processing'])]);
    $payment = expiredDodoSession();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertExactJson(['state' => 'waiting']);
});

it('fails closed with 502 when the guard read fails or the status is unknown', function () {
    $payment = expiredDodoSession();

    Http::fake(['*/checkouts/cks_old' => Http::response([], 500)]);
    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(502);

    Http::fake(['*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_status' => 'brand_new_status'])]);
    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(502);

    Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    expect($payment->fresh()->dodo_session_id)->toBe('cks_old');
});

it('replaces an expired session that had no payment', function () {
    Http::fake([
        '*/checkouts/cks_old' => Http::response(['id' => 'cks_old', 'payment_id' => null, 'payment_status' => null]),
        '*/checkouts' => Http::response(['session_id' => 'cks_new', 'checkout_url' => 'https://test.checkout.dodopayments.com/session/cks_new']),
    ]);
    $payment = expiredDodoSession();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://test.checkout.dodopayments.com/session/cks_new']);
    expect($payment->fresh()->dodo_session_id)->toBe('cks_new');
});

it('limits checkout calls to 10 per payment per hour', function () {
    Http::fake();
    $payment = dodoCheckoutPayment();

    foreach (range(1, 10) as $i) {
        $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(422);
    }

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(429);
});

// ---- Pay page, return state and status (AC-5, AC-9, AC-10) ----

it('renders the pay page with no secrets in the props', function () {
    $payment = dodoCheckoutPayment([], ['dodo_session_id' => null]);

    $this->get("/pay/{$payment->uuid}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('ClientPayment/PayDodo')
            ->where('hasSession', false)->where('returnStatus', null)
            ->missing('payment.dodo_checkout_url')->missing('dodoAccount'));
});

it('shows a display only return status and ignores the rest of the query', function () {
    $payment = dodoCheckoutPayment();

    $this->get("/pay/{$payment->uuid}?status=succeeded&payment_id=pay_x&email=a@b.c")
        ->assertInertia(fn (Assert $page) => $page->where('returnStatus', 'succeeded'));
    $this->get("/pay/{$payment->uuid}?status=failed")
        ->assertInertia(fn (Assert $page) => $page->where('returnStatus', 'failed'));
    $this->get("/pay/{$payment->uuid}?status=whatever")
        ->assertInertia(fn (Assert $page) => $page->where('returnStatus', 'failed'));

    expect($payment->fresh()->status)->toBe('pending');
});

it('still shows the waiting page for a pending payment with a session after the account is deactivated or the payment expired', function () {
    $payment = dodoCheckoutPayment(['is_active' => false], ['dodo_session_id' => 'cks_1', 'expires_at' => now()->subDay()]);

    $this->get("/pay/{$payment->uuid}")
        ->assertInertia(fn (Assert $page) => $page->component('ClientPayment/PayDodo')->where('hasSession', true));
});

it('shows Unavailable for an inactive account with no session', function () {
    $payment = dodoCheckoutPayment(['is_active' => false]);

    $this->get("/pay/{$payment->uuid}")->assertInertia(fn (Assert $page) => $page->component('ClientPayment/Unavailable'));
});

it('sends a completed Dodo payment to Success', function () {
    $payment = dodoCheckoutPayment([], ['status' => 'completed']);

    $this->get("/pay/{$payment->uuid}")->assertRedirect(route('pay.success', $payment));
});

it('reports only a state from the status poll and never calls Dodo', function () {
    Http::fake();
    $pending = dodoCheckoutPayment();
    $done = dodoCheckoutPayment([], ['status' => 'completed']);
    $cancelled = dodoCheckoutPayment([], ['status' => 'cancelled']);
    $deleted = dodoCheckoutPayment();
    $deleted->delete();
    $inactive = dodoCheckoutPayment(['is_active' => false]);

    $this->getJson("/pay/{$pending->uuid}/dodo/status")->assertExactJson(['state' => 'waiting']);
    $this->getJson("/pay/{$done->uuid}/dodo/status")->assertExactJson(['state' => 'completed']);
    $this->getJson("/pay/{$cancelled->uuid}/dodo/status")->assertExactJson(['state' => 'unavailable']);
    $this->getJson("/pay/{$deleted->uuid}/dodo/status")->assertExactJson(['state' => 'unavailable']);
    $this->getJson("/pay/{$inactive->uuid}/dodo/status")->assertExactJson(['state' => 'waiting']);
    $this->getJson('/pay/'.Payment::factory()->create()->uuid.'/dodo/status')->assertNotFound();

    Http::assertNothingSent();
});

it('answers 409 and makes no Dodo call while another request holds the checkout lock', function () {
    Http::fake();
    $payment = dodoCheckoutPayment();
    giveDodoConsent($payment);

    $lock = Cache::lock('dodo:checkout:'.$payment->id, 60);
    expect($lock->get())->toBeTrue();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(409);

    Http::assertNothingSent();
    $lock->release();
});

it('holds the checkout lock for longer than one guard read plus one create call', function () {
    expect(config('services.dodo.lock_seconds'))->toBeGreaterThan(2 * (config('services.dodo.timeout') + config('services.dodo.connect_timeout')));
});
