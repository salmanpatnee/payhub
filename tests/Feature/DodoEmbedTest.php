<?php

use App\Models\DodoAccount;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// Spec 0018: Dodo inline (embed) checkout as an optional mode per account.

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('dodo-checkout');
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
});

function embedPayment(string $mode = 'embed', array $account = []): Payment
{
    $account = DodoAccount::factory()->create(array_merge(['checkout_mode' => $mode], $account));

    return Payment::factory()->dodo()->create([
        'status' => 'pending',
        'amount' => 1234,
        'currency' => 'usd',
        'dodo_account_id' => $account->id,
    ]);
}

function embedConsent(Payment $payment): void
{
    $payment->consents()->create([
        'policy_versions' => ['terms' => '1', 'refund' => '1', 'privacy' => '1'],
        'ip_address' => '127.0.0.1',
        'accepted_at' => now(),
    ]);
}

function embedAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('passes the checkout mode and SDK mode to the pay page', function (string $mode, string $environment, string $sdkMode) { // AC-2
    $payment = embedPayment($mode, ['environment' => $environment]);

    $this->get("/pay/{$payment->uuid}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('ClientPayment/PayDodo')
        ->where('checkoutMode', $mode)
        ->where('dodoEnvironment', $sdkMode));
})->with([
    ['embed', 'test_mode', 'test'],
    ['embed', 'live_mode', 'live'],
    ['redirect', 'test_mode', 'test'],
]);

it('sends the embed method list without apple pay for an embed account only', function (string $mode, array $expected) { // AC-3
    Http::fake(['*/checkouts' => Http::response(['session_id' => 'cks_1', 'checkout_url' => 'https://test.checkout.dodopayments.com/session/cks_1'], 200)]);
    $payment = embedPayment($mode);
    embedConsent($payment);

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertOk()->assertJson(['url' => 'https://test.checkout.dodopayments.com/session/cks_1']);

    Http::assertSent(fn ($request) => $request->data()['allowed_payment_method_types'] === $expected);
})->with([
    'embed' => ['embed', ['credit', 'debit', 'google_pay']],
    'redirect' => ['redirect', ['credit', 'debit', 'apple_pay', 'google_pay']],
]);

it('creates no session until consent is recorded', function () { // AC-4
    Http::fake();
    $payment = embedPayment();

    $this->postJson("/pay/{$payment->uuid}/dodo/checkout")->assertStatus(422);

    Http::assertNothingSent();
    expect($payment->fresh()->dodo_session_id)->toBeNull();
});

it('never changes the payment status from a frame event or a return query', function () { // AC-7
    $payment = embedPayment();

    $this->postJson("/pay/{$payment->uuid}/dodo/event", ['event' => 'frame_error', 'message' => 'payment succeeded'])->assertNoContent();
    $this->get("/pay/{$payment->uuid}?status=succeeded")->assertOk();

    expect($payment->fresh()->status)->toBe('pending');
    $this->getJson("/pay/{$payment->uuid}/dodo/status")->assertJson(['state' => 'waiting']);
});

it('stores a cleaned frame event row and refuses an unknown event name', function () { // AC-9, AC-10
    $payment = embedPayment();

    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'])
        ->postJson("/pay/{$payment->uuid}/dodo/event", [
            'event' => 'frame_error',
            'code' => 'card_declined',
            'message' => "bad\x00text 4242424242424242 ".str_repeat('x', 400),
        ])->assertNoContent();

    $row = $payment->dodoPageEvents()->sole();
    expect($row->event)->toBe('frame_error')
        ->and($row->code)->toBe('card_declined')
        ->and($row->message)->not->toContain("\x00")
        ->and($row->message)->not->toContain('4242424242424242')
        ->and(strlen($row->message))->toBeLessThanOrEqual(255)
        ->and($row->client_info)->toBe('Chrome on Windows, desktop');

    $this->postJson("/pay/{$payment->uuid}/dodo/event", ['event' => 'payment_succeeded'])->assertStatus(422);
    expect($payment->dodoPageEvents()->count())->toBe(1);
});

it('limits frame events to 20 per payment per hour', function () { // AC-9
    $payment = embedPayment();

    foreach (range(1, 20) as $i) {
        $this->postJson("/pay/{$payment->uuid}/dodo/event", ['event' => 'frame_not_ready'])->assertNoContent();
    }

    $this->postJson("/pay/{$payment->uuid}/dodo/event", ['event' => 'frame_not_ready'])->assertStatus(429);
});

it('refuses frame events for a payment that is not a Dodo payment', function () { // AC-9
    $payment = Payment::factory()->create(['status' => 'pending']);

    $this->postJson("/pay/{$payment->uuid}/dodo/event", ['event' => 'frame_error'])->assertNotFound();
});

it('shows the frame events to admins on the payment page and to nobody else', function () { // AC-10
    $payment = embedPayment();
    $payment->dodoPageEvents()->create(['event' => 'frame_not_ready', 'message' => 'slow']);

    $this->actingAs(embedAdmin())->get("/payments/{$payment->uuid}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('frameEvents', 1)
        ->where('frameEvents.0.event', 'frame_not_ready'));

    $agent = User::factory()->create();
    $agent->assignRole('agent');
    $this->actingAs($agent)->get("/payments/{$payment->uuid}")->assertForbidden();
});

it('deletes frame events with the payment', function () { // AC-10
    $payment = embedPayment();
    $payment->dodoPageEvents()->create(['event' => 'mount_failed']);

    $payment->forceDelete();

    expect(App\Models\DodoPageEvent::count())->toBe(0);
});

it('adds the Dodo hosts to the CSP of an embed account only', function () { // AC-11
    $embed = embedPayment('embed');
    $redirect = embedPayment('redirect');
    $stripe = Payment::factory()->create(['status' => 'pending']);

    $embedCsp = $this->get("/pay/{$embed->uuid}")->headers->get('Content-Security-Policy');
    $redirectCsp = $this->get("/pay/{$redirect->uuid}")->headers->get('Content-Security-Policy');
    $stripeCsp = $this->get("/pay/{$stripe->uuid}")->headers->get('Content-Security-Policy');

    expect($embedCsp)->toContain('https://test.checkout.dodopayments.com')
        // Dodo's wallet SDK script, blocked on the first staging run (2026-12-05).
        ->and($embedCsp)->toContain('https://sdk-v2.custom.hs.dodopayments.com')
        ->and($redirectCsp)->not->toContain('dodopayments.com')
        ->and($stripeCsp)->not->toContain('dodopayments.com');
});

it('uses the live Dodo hosts for a live mode embed account and not the test ones', function () { // AC-11
    $live = embedPayment('embed', ['environment' => 'live_mode']);

    $csp = $this->get("/pay/{$live->uuid}")->headers->get('Content-Security-Policy');

    // Dodo's wallet SDK script host for live, blocked on production (2026-12-08).
    expect($csp)->toContain('https://sdk-v2.hs.dodopayments.com')
        ->and($csp)->toContain('https://api.hs.dodopayments.com')
        ->and($csp)->toContain('https://checkout.dodopayments.com')
        ->and($csp)->not->toContain('sdk-v2.custom.hs.dodopayments.com')
        ->and($csp)->not->toContain('test.checkout.dodopayments.com');
});

it('lets an admin set and change the checkout mode, and refuses a bad value', function () { // AC-1
    $admin = embedAdmin();
    $account = DodoAccount::factory()->create();
    expect($account->fresh()->checkout_mode)->toBe('redirect');

    $payload = ['account_name' => 'Acme', 'environment' => 'test_mode', 'checkout_mode' => 'embed', 'product_id_usd' => 'pdt_abc'];

    $this->actingAs($admin)->put("/admin/dodo-accounts/{$account->id}", $payload)->assertSessionHasNoErrors();
    expect($account->fresh()->checkout_mode)->toBe('embed');

    $this->actingAs($admin)->put("/admin/dodo-accounts/{$account->id}", array_merge($payload, ['checkout_mode' => 'redirect']))->assertSessionHasNoErrors();
    expect($account->fresh()->checkout_mode)->toBe('redirect');

    $this->actingAs($admin)->put("/admin/dodo-accounts/{$account->id}", array_merge($payload, ['checkout_mode' => 'popup']))->assertSessionHasErrors('checkout_mode');
    expect($account->fresh()->checkout_mode)->toBe('redirect');
});

it('stops a non admin from changing the checkout mode', function () { // AC-1
    $account = DodoAccount::factory()->create();
    $agent = User::factory()->create();
    $agent->assignRole('agent');

    $this->actingAs($agent)->put("/admin/dodo-accounts/{$account->id}", ['account_name' => 'x', 'environment' => 'test_mode', 'checkout_mode' => 'embed'])->assertForbidden();
    expect($account->fresh()->checkout_mode)->toBe('redirect');
});
