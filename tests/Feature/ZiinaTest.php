<?php

use App\Jobs\SendPaymentNotification;
use App\Models\Brand;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\User;
use App\Models\ZiinaAccount;
use App\Models\ZiinaIntent;
use App\Services\Ziina\ZiinaChargeResolver;
use App\Services\Ziina\ZiinaStalePaymentSweep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Queue::fake([SendPaymentNotification::class]);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
});

function ziinaPayment(array $overrides = [], bool $consent = true): Payment
{
    $payment = Payment::factory()->ziina()->create(array_merge([
        'amount' => 1234,
        'currency' => 'usd',
        'status' => 'pending',
    ], $overrides));

    if ($consent) {
        $payment->consents()->create([
            'policy_versions' => ['terms' => '1'],
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'accepted_at' => now(),
        ]);
    }

    return $payment;
}

function ziinaIntent(Payment $payment, array $overrides = []): ZiinaIntent
{
    return ZiinaIntent::create(array_merge([
        'payment_id' => $payment->id,
        'ziina_account_id' => $payment->ziina_account_id,
        'intent_id' => 'intent-1',
        'redirect_url' => 'https://pay.ziina.com/payment_intent/intent-1',
        'amount' => $payment->amount,
        'currency' => $payment->currency,
        'expires_at' => now()->addHour(),
        'is_test' => true,
        'last_status' => 'requires_payment_instrument',
    ], $overrides));
}

function ziinaReply(string $status, array $overrides = []): array
{
    return array_merge([
        'id' => 'intent-1',
        'account_id' => 'acct-1',
        'status' => $status,
        'amount' => 1234,
        'currency_code' => 'USD',
        'redirect_url' => 'https://pay.ziina.com/payment_intent/intent-1',
    ], $overrides);
}

// ---- Checkout (AC-3, AC-4) ----

it('creates one intent from the saved amount and reuses it on a second click', function () {
    Http::fake(['*/payment_intent' => Http::response(ziinaReply('requires_payment_instrument'), 201), '*' => Http::response(ziinaReply('requires_payment_instrument'))]);
    $payment = ziinaPayment(['reference_code' => 123]);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertOk()->assertExactJson(['url' => 'https://pay.ziina.com/payment_intent/intent-1']);
    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertOk();

    expect(ZiinaIntent::count())->toBe(1);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request['amount'] === 1234
        && $request['currency_code'] === 'USD'
        && $request['test'] === true
        && $request['allow_tips'] === false
        && is_string($request['expiry'])
        && str_ends_with($request['message'], '#000123'));
});

it('creates nothing when the old link cannot be looked up', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $payment = ziinaPayment();
    ziinaIntent($payment);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertStatus(409);

    expect(ZiinaIntent::count())->toBe(1);
});

it('makes a new link once Ziina reports the old one canceled', function () {
    Http::fake([
        '*/payment_intent/intent-1' => Http::response(ziinaReply('canceled')),
        '*/payment_intent' => Http::response(ziinaReply('requires_payment_instrument', ['id' => 'intent-2', 'redirect_url' => 'https://pay.ziina.com/payment_intent/intent-2']), 201),
    ]);
    $payment = ziinaPayment();
    ziinaIntent($payment);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertOk()->assertExactJson(['url' => 'https://pay.ziina.com/payment_intent/intent-2']);
});

it('refuses checkout without consent', function () {
    $payment = ziinaPayment(consent: false);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertStatus(422);
});

// ---- Resolver (AC-5, AC-6, AC-9, AC-11, AC-14) ----

it('completes a payment once with one notification', function () {
    Http::fake(['*' => Http::response(ziinaReply('completed'))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);

    $resolver = app(ZiinaChargeResolver::class);
    $resolver->resolve($intent, ZiinaChargeResolver::SOURCE_WEBHOOK);
    $resolver->resolve($intent->fresh(), ZiinaChargeResolver::SOURCE_WEBHOOK);

    expect($payment->fresh()->status)->toBe('completed')
        ->and($payment->fresh()->ziina_intent_id)->toBe('intent-1')
        ->and($payment->paymentAttempts()->count())->toBe(1);
    Queue::assertPushed(SendPaymentNotification::class, 1);
});

it('leaves a mismatched amount pending', function () {
    Http::fake(['*' => Http::response(ziinaReply('completed', ['amount' => 999]))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_POLL);

    expect($payment->fresh()->status)->toBe('pending')
        ->and($intent->fresh()->resolution)->toBe('mismatch')
        ->and($payment->paymentAttempts()->first()->status)->toBe('failed');
});

it('writes an attempt row for a failed try and stays pending', function () {
    Http::fake(['*' => Http::response(ziinaReply('failed', ['latest_error' => ['code' => '402', 'message' => 'Declined']]))]);
    $payment = ziinaPayment();

    app(ZiinaChargeResolver::class)->resolve(ziinaIntent($payment), ZiinaChargeResolver::SOURCE_POLL);

    expect($payment->fresh()->status)->toBe('pending')
        ->and($payment->paymentAttempts()->first()->error_code)->toBe('402');
});

it('ignores a test link once the account is in real mode', function () {
    Http::fake(['*' => Http::response(ziinaReply('completed'))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);
    ZiinaAccount::query()->update(['is_test_mode' => false]);

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);

    expect($payment->fresh()->status)->toBe('pending')->and($intent->fresh()->resolution)->toBe('test_ignored');
});

it('never completes a deleted payment', function () {
    Http::fake(['*' => Http::response(ziinaReply('completed'))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);
    $payment->delete();

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);

    expect(Payment::withTrashed()->find($payment->id)->status)->toBe('pending')
        ->and($intent->fresh()->resolution)->toBe('not_payable');
});

it('sweeps an older replaced link that was paid late', function () {
    Http::fake([
        '*/payment_intent/intent-1' => Http::response(ziinaReply('completed')),
        '*/payment_intent/intent-2' => Http::response(ziinaReply('requires_payment_instrument', ['id' => 'intent-2'])),
    ]);
    $payment = ziinaPayment();
    ziinaIntent($payment, ['last_status' => 'failed']);
    ziinaIntent($payment, ['intent_id' => 'intent-2']);

    (new ZiinaStalePaymentSweep)();

    expect($payment->fresh()->status)->toBe('completed');
});

// ---- Webhook (AC-7) ----

it('refuses a bad signature and only looks up on a good one', function () {
    Http::fake(['*' => Http::response(ziinaReply('completed'))]);
    $payment = ziinaPayment();
    ziinaIntent($payment);
    $account = $payment->ziinaAccount;
    $account->webhook_secret = 'hook-secret';
    $account->save();

    $body = json_encode(['event' => 'payment_intent.status.updated', 'data' => ['id' => 'intent-1', 'status' => 'completed']]);
    $send = fn (string $signature) => $this->call('POST', "/webhook/ziina/{$account->id}", server: ['HTTP_X_HMAC_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], content: $body);

    $send('wrong')->assertStatus(401);
    expect($payment->fresh()->status)->toBe('pending');

    $send(hash_hmac('sha256', $body, 'hook-secret'))->assertOk();
    $this->app->terminate();
    expect($payment->fresh()->status)->toBe('completed');
});

// ---- Register command (AC-12) ----

it('saves the webhook secret only when Ziina accepts it', function () {
    Http::fake(['*/webhook' => Http::sequence()->push(['success' => false])->push(['success' => true])]);
    $account = ZiinaAccount::factory()->create();

    $this->artisan('ziina:register-webhook', ['--url' => 'https://pay.example.com', '--force' => true])->assertFailed();
    expect($account->fresh()->webhook_secret)->toBeNull();

    $this->artisan('ziina:register-webhook', ['--url' => 'https://pay.example.com', '--force' => true])->assertSuccessful();
    expect(strlen($account->fresh()->webhook_secret))->toBe(64);
});

// ---- Admin, forms and locks (AC-1, AC-2, AC-10, AC-15) ----

it('keeps account pages for admins only', function () {
    $agent = tap(User::factory()->create())->assignRole('agent');

    $this->actingAs($agent)->get('/admin/ziina-accounts')->assertForbidden();
});

it('will not change the key while a link may still be paid', function () {
    $admin = tap(User::factory()->create())->assignRole('admin');
    $payment = ziinaPayment();
    ziinaIntent($payment);

    $this->actingAs($admin)->put("/admin/ziina-accounts/{$payment->ziina_account_id}", [
        'account_name' => 'Same', 'is_test_mode' => true, 'api_key' => 'new-key',
    ])->assertSessionHasErrors('api_key');
});

it('blocks deleting a payment with an open link', function () {
    $admin = tap(User::factory()->create())->assignRole('admin');
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);

    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect($payment->fresh()->trashed())->toBeFalse();

    $intent->update(['last_status' => 'canceled']);
    $this->actingAs($admin)->delete("/payments/{$payment->uuid}");
    expect(Payment::withTrashed()->find($payment->id)->trashed())->toBeTrue();
});

it('refuses a USD amount under 0.55 and a PKR currency', function (string $amount, string $currency, string $field) {
    $admin = tap(User::factory()->create())->assignRole('admin');
    $account = ZiinaAccount::factory()->create();

    $this->actingAs($admin)->post('/payments', [
        'provider' => 'ziina', 'account_id' => $account->id, 'currency' => $currency, 'amount' => $amount, 'client_name' => 'Alice',
    ])->assertSessionHasErrors($field);
})->with([
    ['0.54', 'usd', 'amount'],
    ['10', 'pkr', 'currency'],
]);

// ---- A failed link that expired (AC-4, AC-10) ----

it('closes a failed link only when Ziina still says failed after it expired', function (int $minutesPastExpiry, bool $closed) {
    Http::fake(['*' => Http::response(ziinaReply('failed'))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment, ['expires_at' => now()->subMinutes($minutesPastExpiry)]);

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);

    expect($intent->fresh()->isClosed())->toBe($closed)
        ->and($payment->fresh()->hasOpenZiinaLink())->toBe(! $closed)
        ->and($payment->ziinaAccount->hasLinkThatNeedsKey())->toBeTrue();
})->with([
    'inside the margin' => [4, false],
    'past the margin' => [6, true],
]);

it('makes a new link after a failed one expired', function () {
    Http::fake([
        '*/payment_intent/intent-1' => Http::response(ziinaReply('failed')),
        '*/payment_intent' => Http::response(ziinaReply('requires_payment_instrument', ['id' => 'intent-2', 'redirect_url' => 'https://pay.ziina.com/payment_intent/intent-2']), 201),
    ]);
    $payment = ziinaPayment();
    ziinaIntent($payment, ['expires_at' => now()->subHour()]);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertOk()->assertExactJson(['url' => 'https://pay.ziina.com/payment_intent/intent-2']);
});

it('never closes an expired failed link on a failed lookup', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment, ['last_status' => 'failed', 'expires_at' => now()->subHour()]);

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);

    expect($intent->fresh()->isClosed())->toBeFalse();
});

it('frees the key and stops sweeping an old expired failed link', function () {
    Http::fake();
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment, ['last_status' => ZiinaIntent::STATUS_EXPIRED_FAILED]);
    $intent->forceFill(['created_at' => now()->subDays(4), 'checked_at' => now()->subDays(2)])->save();

    (new ZiinaStalePaymentSweep)();

    expect($payment->ziinaAccount->hasLinkThatNeedsKey())->toBeFalse();
    Http::assertNothingSent();
});

// ---- Status endpoint (AC-8, AC-9) ----

it('reports the state of a payment to the pay page', function (string $ziinaStatus, string $state) {
    Http::fake(['*' => Http::response(ziinaReply($ziinaStatus))]);
    $payment = ziinaPayment();
    ziinaIntent($payment);

    $this->getJson("/pay/{$payment->uuid}/ziina/status")->assertOk()->assertExactJson(['state' => $state]);
})->with([
    ['completed', 'completed'],
    ['pending', 'waiting'],
    ['failed', 'retry'],
    ['canceled', 'retry'],
]);

it('reports unavailable for an inactive account and asks Ziina once in the limit window', function () {
    Http::fake(['*' => Http::response(ziinaReply('pending'))]);
    $payment = ziinaPayment();
    ziinaIntent($payment);
    ZiinaAccount::query()->update(['is_active' => false]);

    $this->getJson("/pay/{$payment->uuid}/ziina/status")->assertExactJson(['state' => 'unavailable']);
    $this->getJson("/pay/{$payment->uuid}/ziina/status")->assertExactJson(['state' => 'unavailable']);

    Http::assertSentCount(1);
});

// ---- Checkout refusals (AC-4) ----

it('creates no new link while the old one cannot be reused', function (string $status, array $intent) {
    Http::fake(['*' => Http::response(ziinaReply($status))]);
    $payment = ziinaPayment();
    ziinaIntent($payment, $intent);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertStatus(409);

    expect(ZiinaIntent::count())->toBe(1);
})->with([
    'payment in progress' => ['pending', []],
    'too close to expiry' => ['requires_payment_instrument', fn () => ['expires_at' => now()->addMinutes(2)]],
    'made in the other mode' => ['requires_payment_instrument', ['is_test' => false]],
]);

it('refuses checkout on an inactive account', function () {
    Http::fake();
    $payment = ziinaPayment();
    ZiinaAccount::query()->update(['is_active' => false]);

    $this->postJson("/pay/{$payment->uuid}/ziina/checkout")->assertStatus(409);

    Http::assertNothingSent();
});

// ---- Second, cancelled and moved payments (AC-9, AC-14) ----

it('marks a second paid link as a duplicate', function () {
    Http::fake([
        '*/payment_intent/intent-1' => Http::response(ziinaReply('completed')),
        '*/payment_intent/intent-2' => Http::response(ziinaReply('completed', ['id' => 'intent-2'])),
    ]);
    $payment = ziinaPayment();
    $first = ziinaIntent($payment);
    $second = ziinaIntent($payment, ['intent_id' => 'intent-2']);

    app(ZiinaChargeResolver::class)->resolve($first, ZiinaChargeResolver::SOURCE_POLL);
    app(ZiinaChargeResolver::class)->resolve($second, ZiinaChargeResolver::SOURCE_POLL);

    expect($second->fresh()->resolution)->toBe('duplicate')
        ->and($payment->fresh()->ziina_intent_id)->toBe('intent-1');
    Queue::assertPushed(SendPaymentNotification::class, 1);
});

it('never completes a cancelled or moved payment', function (callable $change) {
    Http::fake(['*' => Http::response(ziinaReply('completed'))]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);
    $change($payment);

    app(ZiinaChargeResolver::class)->resolve($intent, ZiinaChargeResolver::SOURCE_SWEEP);

    expect($payment->fresh()->status)->not->toBe('completed')
        ->and($intent->fresh()->resolution)->toBe('not_payable');
    Queue::assertNothingPushed();
})->with([
    'cancelled' => [fn (Payment $p) => $p->forceFill(['status' => 'cancelled'])->save()],
    'moved to another account' => [fn (Payment $p) => $p->forceFill(['ziina_account_id' => ZiinaAccount::factory()->create()->id])->save()],
]);

it('writes an attempt row for a canceled and an expired link', function (int $minutes, string $status) {
    Http::fake(['*' => Http::response(ziinaReply('canceled'))]);
    $payment = ziinaPayment();

    app(ZiinaChargeResolver::class)->resolve(ziinaIntent($payment, ['expires_at' => now()->addMinutes($minutes)]), ZiinaChargeResolver::SOURCE_SWEEP);

    expect($payment->paymentAttempts()->first()->status)->toBe($status);
})->with([
    'canceled before expiry' => [30, 'cancelled'],
    'expired' => [-30, 'failed'],
]);

// ---- Edit lock, portal skip, agent slot, key (AC-1, AC-10, AC-11) ----

it('blocks changing the amount while a link is open', function () {
    $admin = tap(User::factory()->create())->assignRole('admin');
    $payment = ziinaPayment(['brand_id' => Brand::factory(), 'relationship_manager_id' => RelationshipManager::factory()]);
    $intent = ziinaIntent($payment);
    $form = [
        'provider' => 'ziina', 'account_id' => $payment->ziina_account_id, 'brand_id' => $payment->brand_id,
        'relationship_manager_id' => $payment->relationship_manager_id, 'currency' => 'usd', 'amount' => '20.00',
        'client_name' => 'Alice',
    ];

    $this->actingAs($admin)->patch("/payments/{$payment->uuid}", $form);
    expect($payment->fresh()->amount)->toBe(1234);

    $intent->update(['last_status' => 'canceled']);
    $this->actingAs($admin)->patch("/payments/{$payment->uuid}", $form)->assertSessionHasNoErrors();
    expect($payment->fresh()->amount)->toBe(2000);
});

it('never sends a test payment to the sales portal', function () {
    config([
        'portal.url' => 'https://portal.test/payhook/completed', 'portal.secret' => 's',
        'portal.source' => 'prism', 'portal.start' => '2026-01-01',
    ]);
    Http::fake(['portal.test/*' => Http::response(['result' => 'confirmed'])]);
    $payment = ziinaPayment();
    $intent = ziinaIntent($payment);
    $payment->forceFill(['status' => 'completed', 'paid_at' => now(), 'ziina_intent_id' => 'intent-1'])->save();

    $this->artisan('portal:deliver-completed');
    Http::assertNothingSent();

    $intent->update(['is_test' => false]);
    $this->artisan('portal:deliver-completed');
    Http::assertSentCount(1);
});

it('gives an agent without a Ziina slot a validation error', function () {
    $agent = tap(User::factory()->create())->assignRole('agent');
    $account = ZiinaAccount::factory()->create();

    $this->actingAs($agent)->post('/payments', [
        'provider' => 'ziina', 'account_id' => $account->id, 'currency' => 'usd', 'amount' => '10', 'client_name' => 'Alice',
    ])->assertSessionHasErrors('currency');

    expect(Payment::count())->toBe(0);
});

it('saves an account without showing or losing the key', function () {
    $admin = tap(User::factory()->create())->assignRole('admin');
    $account = ZiinaAccount::factory()->create();

    $page = $this->actingAs($admin)->get("/admin/ziina-accounts/{$account->id}/edit")->assertOk();
    expect($page->getContent())->not->toContain('ziina_placeholder_for_dev_only');

    $this->actingAs($admin)->put("/admin/ziina-accounts/{$account->id}", ['account_name' => 'New name', 'is_test_mode' => true])
        ->assertSessionHasNoErrors();
    expect($account->fresh()->api_key)->toBe('ziina_placeholder_for_dev_only');
});

// ---- Test connection ----

it('tests the saved key with a payment lookup that finds nothing', function (int $status, array $body, bool $ok) {
    // Ziina answers an API key on /account with 401 (OAuth only), so the check must not use it.
    Http::fake(['*/account' => Http::response([], 401), '*/payment_intent/*' => Http::response($body, $status)]);
    $admin = tap(User::factory()->create())->assignRole('admin');
    $account = ZiinaAccount::factory()->create();

    $response = $this->actingAs($admin)->post("/admin/ziina-accounts/{$account->id}/test-connection");

    $ok ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('ziina_api');
    Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer ziina_placeholder_for_dev_only'));
})->with([
    'good key' => [400, ['code' => 'PAYMENT_INTENT_NOT_FOUND'], true],
    'bad key' => [401, ['message' => 'Unauthorized'], false],
    'other 400' => [400, ['code' => 'SOMETHING_ELSE'], false],
    'Ziina down' => [500, [], false],
]);
