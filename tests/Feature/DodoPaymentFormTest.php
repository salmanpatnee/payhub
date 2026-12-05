<?php

use App\Models\Brand;
use App\Models\DodoAccount;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\User;
use App\Models\UserPaymentAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
});

function dodoFormAdmin(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole('admin');

    return $user;
}

function dodoPaymentPayload(DodoAccount $account, array $overrides = []): array
{
    return array_merge([
        'brand_id' => Brand::factory()->create()->id,
        'relationship_manager_id' => RelationshipManager::factory()->create()->id,
        'provider' => 'dodo',
        'account_id' => $account->id,
        'currency' => 'usd',
        'amount' => '12.34',
        'client_name' => 'Alice Smith',
        'client_email' => 'alice@example.com',
        'package' => 'standard',
    ], $overrides);
}

// ---- Creating (AC-3) ----

it('creates a USD and a GBP payment against one Dodo account', function () {
    $account = DodoAccount::factory()->create();
    $admin = dodoFormAdmin();

    foreach (['usd', 'gbp'] as $currency) {
        $this->actingAs($admin)->post('/payments', dodoPaymentPayload($account, ['currency' => $currency]))->assertSessionDoesntHaveErrors();
    }

    expect(Payment::where('dodo_account_id', $account->id)->orderBy('id')->pluck('currency')->all())->toBe(['usd', 'gbp']);
    expect(Payment::first()->provider->value)->toBe('dodo');
});

it('rejects PKR', function () {
    $account = DodoAccount::factory()->create();

    $this->actingAs(dodoFormAdmin())->post('/payments', dodoPaymentPayload($account, ['currency' => 'pkr']))->assertSessionHasErrors('currency');
});

it('requires a client email', function () {
    $account = DodoAccount::factory()->create();

    $this->actingAs(dodoFormAdmin())->post('/payments', dodoPaymentPayload($account, ['client_email' => '']))
        ->assertSessionHasErrors(['client_email' => 'Client email is required for Dodo payments.']);
});

it('enforces the minimum and maximum per currency', function (string $currency, string $amount, bool $ok) {
    $account = DodoAccount::factory()->create();
    $response = $this->actingAs(dodoFormAdmin())->post('/payments', dodoPaymentPayload($account, ['currency' => $currency, 'amount' => $amount]));

    $ok ? $response->assertSessionDoesntHaveErrors() : $response->assertSessionHasErrors('amount');
})->with([
    ['usd', '0.49', false],
    ['usd', '0.50', true],
    ['gbp', '0.29', false],
    ['gbp', '0.30', true],
    ['usd', '50000.00', true],
    ['usd', '50000.01', false],
]);

it('refuses a payment when the account has no product for the currency', function () {
    $account = DodoAccount::factory()->create(['product_id_gbp' => null]);
    $admin = dodoFormAdmin();

    $this->actingAs($admin)->post('/payments', dodoPaymentPayload($account, ['currency' => 'gbp']))->assertSessionHasErrors('amount');
    $this->actingAs($admin)->post('/payments', dodoPaymentPayload($account, ['currency' => 'usd']))->assertSessionDoesntHaveErrors();
});

it('lets an agent with a Dodo slot create a payment', function () {
    $account = DodoAccount::factory()->create();
    $agent = User::factory()->create(['email_verified_at' => now()]);
    $agent->assignRole('agent');
    $brand = Brand::factory()->create();
    $agent->brands()->attach($brand);
    $rm = RelationshipManager::factory()->create();
    $agent->relationshipManagers()->attach($rm);
    UserPaymentAccount::create(['user_id' => $agent->id, 'currency' => 'usd', 'provider' => 'dodo', 'account_id' => $account->id]);

    $payload = dodoPaymentPayload($account, ['brand_id' => $brand->id, 'relationship_manager_id' => $rm->id]);
    unset($payload['provider'], $payload['account_id']);

    $this->actingAs($agent)->post('/payments', $payload)->assertSessionDoesntHaveErrors();
    expect(Payment::first()->dodo_account_id)->toBe($account->id);

    $this->actingAs($agent)->post('/payments', array_merge($payload, ['client_email' => '']))->assertSessionHasErrors('client_email');
});

// ---- Locks and delete (AC-8) ----

function lockedDodoPayment(array $attrs = []): Payment
{
    return Payment::factory()->dodo()->create(array_merge([
        'status' => 'pending', 'amount' => 1234, 'currency' => 'usd',
        'dodo_session_id' => 'cks_1', 'dodo_checkout_url' => 'https://x.test/cks_1', 'dodo_session_expires_at' => now()->addHour(),
    ], $attrs));
}

it('refuses amount, currency, account and brand changes once a session exists', function (string $field) {
    $payment = lockedDodoPayment();
    $base = dodoPaymentPayload($payment->dodoAccount, ['brand_id' => $payment->brand_id, 'amount' => '12.34']);
    $changed = match ($field) {
        'amount' => ['amount' => '20.00'],
        'currency' => ['currency' => 'gbp'],
        'account' => ['account_id' => DodoAccount::factory()->create()->id],
        'brand' => ['brand_id' => Brand::factory()->create()->id],
    };

    $this->actingAs(dodoFormAdmin())->patch("/payments/{$payment->uuid}", array_merge($base, $changed))->assertSessionHasErrors('amount');
})->with(['amount', 'currency', 'account', 'brand']);

it('allows editing other fields once a session exists', function () {
    $payment = lockedDodoPayment();
    $base = dodoPaymentPayload($payment->dodoAccount, ['brand_id' => $payment->brand_id, 'amount' => '12.34', 'client_name' => 'Renamed']);

    $this->actingAs(dodoFormAdmin())->patch("/payments/{$payment->uuid}", $base)->assertSessionDoesntHaveErrors();
    expect($payment->fresh()->client_name)->toBe('Renamed');
});

it('refuses delete while the session is live', function () {
    Http::fake();
    $payment = lockedDodoPayment();

    $this->actingAs(dodoFormAdmin())->delete("/payments/{$payment->uuid}")->assertRedirect();

    expect(Payment::find($payment->id))->not->toBeNull();
    Http::assertNothingSent();
});

it('refuses delete when an expired session shows a payment in flight or the read fails', function () {
    $payment = lockedDodoPayment(['dodo_session_expires_at' => now()->subHours(2)]);
    $admin = dodoFormAdmin();

    Http::fake(['*/checkouts/cks_1' => Http::response(['id' => 'cks_1', 'payment_id' => 'p', 'payment_status' => 'processing'])]);
    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect(Payment::find($payment->id))->not->toBeNull();

    Http::fake(['*/checkouts/cks_1' => Http::response([], 500)]);
    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect(Payment::find($payment->id))->not->toBeNull();
});

it('allows delete when an expired session shows no payment', function () {
    $payment = lockedDodoPayment(['dodo_session_expires_at' => now()->subHours(2)]);
    Http::fake(['*/checkouts/cks_1' => Http::response(['id' => 'cks_1', 'payment_id' => null, 'payment_status' => null])]);

    $this->actingAs(dodoFormAdmin())->delete("/payments/{$payment->uuid}")->assertRedirect();
    expect(Payment::find($payment->id))->toBeNull();
});

it('allows delete before any session exists', function () {
    $payment = Payment::factory()->dodo()->create(['status' => 'pending']);

    $this->actingAs(dodoFormAdmin())->delete("/payments/{$payment->uuid}")->assertRedirect();
    expect(Payment::find($payment->id))->toBeNull();
});

// ---- Parity surfaces (AC-4) ----

it('exports the Dodo payment id and shows the account name', function () {
    $payment = Payment::factory()->dodo()->create(['dodo_payment_id' => 'pay_dodo_9', 'status' => 'completed']);

    expect($payment->providerAccountName())->toBe($payment->dodoAccount->account_name)
        ->and($payment->provider->label())->toBe('Dodo');
    $this->actingAs(dodoFormAdmin())->get('/payments/export')->assertOk();
});

it('refuses delete while the checkout lock is held and deletes once it is free', function () {
    Http::fake();
    $payment = lockedDodoPayment(['dodo_session_id' => null, 'dodo_checkout_url' => null, 'dodo_session_expires_at' => null]);
    $admin = dodoFormAdmin();

    $lock = Cache::lock('dodo:checkout:'.$payment->id, 60);
    expect($lock->get())->toBeTrue();
    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect(Payment::find($payment->id))->not->toBeNull();

    $lock->release();
    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect(Payment::find($payment->id))->toBeNull();
});
