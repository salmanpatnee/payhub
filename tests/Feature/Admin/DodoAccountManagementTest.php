<?php

use App\Models\DodoAccount;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
});

function dodoUser(string $role): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->syncRoles([$role]);

    return $user;
}

function dodoForm(array $overrides = []): array
{
    return array_merge([
        'account_name' => 'Acme Dodo',
        'prefix' => 'ACME',
        'environment' => 'test_mode',
        'api_key' => 'dodo_test_secret_value',
        'product_id_usd' => 'pdt_usd',
        'product_id_gbp' => 'pdt_gbp',
    ], $overrides);
}

function dodoProduct(string $currency = 'USD', array $price = []): array
{
    return ['product_id' => 'pdt_x', 'is_recurring' => false, 'price' => array_merge([
        'type' => 'one_time_price', 'currency' => $currency, 'price' => 30, 'pay_what_you_want' => true, 'tax_inclusive' => true,
    ], $price)];
}

// ---- Permissions and storage (AC-1) ----

it('lets only an admin reach Dodo accounts', function () {
    foreach (['agent', 'account'] as $role) {
        $this->actingAs(dodoUser($role))->get('/admin/dodo-accounts')->assertForbidden();
        $this->actingAs(dodoUser($role))->post('/admin/dodo-accounts', dodoForm())->assertForbidden();
    }

    $this->actingAs(dodoUser('admin'))->get('/admin/dodo-accounts')->assertOk();
});

it('stores the key and secret encrypted and never returns them', function () {
    $this->actingAs(dodoUser('admin'))
        ->post('/admin/dodo-accounts', dodoForm(['webhook_secret' => 'whsec_abc']))
        ->assertRedirect('/admin/dodo-accounts');

    $account = DodoAccount::firstOrFail();
    expect($account->api_key)->toBe('dodo_test_secret_value')->and($account->webhook_secret)->toBe('whsec_abc');

    $raw = DB::table('dodo_accounts')->first();
    expect($raw->api_key)->not->toContain('dodo_test_secret_value')->and($raw->webhook_secret)->not->toContain('whsec_abc');

    $this->actingAs(dodoUser('admin'))->get("/admin/dodo-accounts/{$account->id}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('dodoAccount.has_api_key', true)->where('dodoAccount.has_webhook_secret', true)
            ->where('dodoAccount.webhook_endpoint_url', route('webhook.dodo', $account))
            ->missing('dodoAccount.api_key')->missing('dodoAccount.webhook_secret'));
});

it('cannot mass assign the secrets', function () {
    $account = new DodoAccount(['account_name' => 'x', 'api_key' => 'k', 'webhook_secret' => 's']);

    expect($account->api_key)->toBeNull()->and($account->webhook_secret)->toBeNull();
});

it('keeps stored secrets when update fields are blank', function () {
    $account = DodoAccount::factory()->create(['api_key' => 'dodo_test_old', 'webhook_secret' => 'whsec_old']);

    $this->actingAs(dodoUser('admin'))->put("/admin/dodo-accounts/{$account->id}", dodoForm(['api_key' => '', 'webhook_secret' => '']))->assertRedirect();

    $account->refresh();
    expect($account->api_key)->toBe('dodo_test_old')->and($account->webhook_secret)->toBe('whsec_old')->and($account->account_name)->toBe('Acme Dodo');
});

it('only accepts a test key with test mode and a live key with live mode', function () {
    $admin = dodoUser('admin');

    $this->actingAs($admin)->post('/admin/dodo-accounts', dodoForm(['api_key' => 'dodo_test_x', 'environment' => 'live_mode']))->assertSessionHasErrors('api_key');
    $this->actingAs($admin)->post('/admin/dodo-accounts', dodoForm(['api_key' => 'dodo_live_x', 'environment' => 'test_mode']))->assertSessionHasErrors('api_key');
    $this->actingAs($admin)->post('/admin/dodo-accounts', dodoForm(['api_key' => 'dodo_live_x', 'environment' => 'live_mode']))->assertSessionDoesntHaveErrors();

    $stored = DodoAccount::factory()->create(['api_key' => 'dodo_test_stored', 'environment' => 'test_mode']);
    $this->actingAs($admin)->put("/admin/dodo-accounts/{$stored->id}", dodoForm(['api_key' => '', 'environment' => 'live_mode']))->assertSessionHasErrors('api_key');
});

it('activates and deactivates', function () {
    $account = DodoAccount::factory()->create();
    $admin = dodoUser('admin');

    $this->actingAs($admin)->patch("/admin/dodo-accounts/{$account->id}/deactivate")->assertRedirect();
    expect($account->fresh()->is_active)->toBeFalse();
    $this->actingAs($admin)->patch("/admin/dodo-accounts/{$account->id}/activate")->assertRedirect();
    expect($account->fresh()->is_active)->toBeTrue();
});

it('refuses to delete an account that has payments, even deleted ones', function () {
    $account = DodoAccount::factory()->create();
    $payment = Payment::factory()->dodo()->create(['dodo_account_id' => $account->id]);
    $payment->delete();

    $this->actingAs(dodoUser('admin'))->delete("/admin/dodo-accounts/{$account->id}")->assertRedirect()->assertSessionHas('error');
    expect(DodoAccount::find($account->id))->not->toBeNull();

    $empty = DodoAccount::factory()->create();
    $this->actingAs(dodoUser('admin'))->delete("/admin/dodo-accounts/{$empty->id}")->assertRedirect();
    expect(DodoAccount::find($empty->id))->toBeNull();
});

// ---- Test connection (AC-2) ----

it('passes when both products are one time, pay what you want, tax inclusive and cheap enough', function () {
    Http::fake(['*/products/pdt_usd' => Http::response(dodoProduct('USD')), '*/products/pdt_gbp' => Http::response(dodoProduct('GBP'))]);

    $this->actingAs(dodoUser('admin'))->post('/admin/dodo-accounts/test-connection', dodoForm())->assertSessionDoesntHaveErrors();

    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://test.dodopayments.com/') && $r->hasHeader('Authorization', 'Bearer dodo_test_secret_value'));
    expect(DodoAccount::count())->toBe(0);
});

it('names the product and the problem for each failure', function (array $product, string $message) {
    Http::fake(['*/products/pdt_usd' => Http::response($product)]);

    $this->actingAs(dodoUser('admin'))->post('/admin/dodo-accounts/test-connection', dodoForm(['product_id_gbp' => null]))
        ->assertSessionHasErrors(['dodo_api' => $message]);
})->with([
    'not pay what you want' => [dodoProduct('USD', ['pay_what_you_want' => false]), 'The USD product is not set to Pay What You Want. Fix it in Dodo, then test again.'],
    'not tax inclusive' => [dodoProduct('USD', ['tax_inclusive' => false]), 'The USD product is not tax inclusive. Fix it in Dodo, then test again.'],
    'wrong currency' => [dodoProduct('GBP'), 'The USD product is not in USD. Fix it in Dodo, then test again.'],
    'minimum too high' => [dodoProduct('USD', ['price' => 51]), 'The USD product has a minimum price above 50 cents. Fix it in Dodo, then test again.'],
    'subscription' => [dodoProduct('USD', ['type' => 'recurring_price']), 'The USD product is not a one time product. Fix it in Dodo, then test again.'],
]);

it('maps key and product HTTP errors to plain words', function (int $status, string $message) {
    Http::fake(['*/products/*' => Http::response([], $status)]);

    $this->actingAs(dodoUser('admin'))->post('/admin/dodo-accounts/test-connection', dodoForm(['product_id_gbp' => null]))
        ->assertSessionHasErrors(['dodo_api' => $message]);
})->with([
    [401, 'Wrong key. Dodo did not accept this API key for the chosen mode.'],
    [404, 'The USD product was not found. Check the product id and the mode.'],
]);

it('tests a stored account and needs a saved product', function () {
    Http::fake(['*/products/*' => Http::response(dodoProduct('USD'))]);
    $account = DodoAccount::factory()->create(['product_id_usd' => 'pdt_usd', 'product_id_gbp' => null]);

    $this->actingAs(dodoUser('admin'))->post("/admin/dodo-accounts/{$account->id}/test-connection")->assertSessionDoesntHaveErrors();

    $empty = DodoAccount::factory()->create(['product_id_usd' => null, 'product_id_gbp' => null]);
    $this->actingAs(dodoUser('admin'))->post("/admin/dodo-accounts/{$empty->id}/test-connection")->assertSessionHasErrors('dodo_api');
});
