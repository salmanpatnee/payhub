<?php

use App\Exports\PaymentsExport;
use App\Models\Brand;
use App\Models\DodoAccount;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\User;
use App\Services\DashboardMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

// The read side surfaces that were missed for earlier providers (spec 0017, AC-4).

it('exports a Dodo payment with its provider, account and Dodo payment id', function () { // covers: AC-4
    $account = DodoAccount::factory()->create(['account_name' => 'Dodo Main']);
    $payment = Payment::factory()->dodo()->create(['dodo_account_id' => $account->id, 'dodo_payment_id' => 'pay_dodo_9']);

    $row = (new PaymentsExport(Payment::query()))->map($payment->load(['brand', 'dodoAccount', 'relationshipManager']));

    expect($row)->toContain('Dodo')->toContain('Dodo Main')->toContain('pay_dodo_9');
});

it('falls back to the Dodo session id in the export before a payment id exists', function () { // covers: AC-4
    $payment = Payment::factory()->dodo()->create(['dodo_payment_id' => null, 'dodo_session_id' => 'cks_pending']);

    $row = (new PaymentsExport(Payment::query()))->map($payment->load(['brand', 'dodoAccount', 'relationshipManager']));

    expect($row)->toContain('cks_pending');
});

it('shows a Dodo account in Accounts Today with its accepted total', function () { // covers: AC-4
    $account = DodoAccount::factory()->create(['account_name' => 'Dodo Main']);
    Payment::factory()->dodo()->create([
        'dodo_account_id' => $account->id, 'amount' => 4200, 'currency' => 'gbp', 'status' => 'completed', 'paid_at' => now(),
    ]);

    $row = collect(DashboardMetrics::for([])['accountsToday'])->firstWhere('provider', 'dodo');

    expect($row)->not->toBeNull()
        ->and($row['name'])->toBe('Dodo Main')
        ->and($row['accepted'])->toEqualCanonicalizing(['gbp' => 4200]);
});

it('filters the dashboard by the Dodo provider and by one Dodo account', function () { // covers: AC-4
    $account = DodoAccount::factory()->create();
    $other = DodoAccount::factory()->create();
    Payment::factory()->dodo()->create(['dodo_account_id' => $account->id, 'amount' => 1000, 'currency' => 'usd', 'status' => 'completed', 'paid_at' => now()]);
    Payment::factory()->dodo()->create(['dodo_account_id' => $other->id, 'amount' => 2000, 'currency' => 'usd', 'status' => 'completed', 'paid_at' => now()]);
    Payment::factory()->create(['amount' => 5000, 'currency' => 'usd', 'status' => 'completed', 'paid_at' => now()]);

    $byProvider = collect(DashboardMetrics::for(['provider' => 'dodo'])['accountsToday']);
    $byAccount = collect(DashboardMetrics::for(['account' => "dodo:{$account->id}"])['accountsToday']);

    expect($byProvider->pluck('provider')->unique()->all())->toBe(['dodo'])
        ->and($byProvider)->toHaveCount(2)
        ->and($byAccount)->toHaveCount(1)
        ->and($byAccount->first()['accepted'])->toEqualCanonicalizing(['usd' => 1000]);
});

it('lists Dodo accounts in the dashboard account filter and accepts the provider filter', function () { // covers: AC-4
    DodoAccount::factory()->create(['account_name' => 'Dodo Main']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)->get('/dashboard?provider=dodo')
        ->assertOk()
        ->assertSessionHasNoErrors()
        ->assertInertia(fn (Assert $page) => $page->where('filterOptions.accounts', fn ($accounts) => collect($accounts)->contains(fn ($a) => $a['provider'] === 'dodo' && $a['name'] === 'Dodo Main')));
});

it('filters the payments list by the Dodo provider', function () { // covers: AC-4
    $dodo = Payment::factory()->dodo()->create();
    Payment::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)->get('/payments?provider=dodo')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.provider', 'dodo')
            ->where('payments.data.0.uuid', $dodo->uuid));
});

it('lets an admin open a Dodo payment and its edit form without an error', function () { // covers: AC-4
    $payment = Payment::factory()->dodo()->create(['dodo_payment_id' => 'pay_dodo_1']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    $this->actingAs($admin)->get("/payments/{$payment->uuid}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('payment.provider', 'dodo')
            ->where('payment.provider_label', 'Dodo')
            ->where('payment.provider_reference', 'pay_dodo_1'));

    $this->actingAs($admin)->get("/payments/{$payment->uuid}/edit")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('payment.provider', 'dodo')
            ->where('payment.account_id', $payment->dodo_account_id));
});

it('counts Dodo payments in the central summary', function () { // covers: AC-4
    config([
        'central.token_hash_current' => hash('sha256', 'dodo-token'),
        'central.token_hash_next' => null,
        'central.require_https' => false,
    ]);
    Payment::factory()->dodo()->create(['status' => 'completed', 'currency' => 'gbp', 'amount' => 1500, 'paid_at' => now()]);

    $this->getJson('/api/central/v1/summary', ['Authorization' => 'Bearer dodo-token'])
        ->assertOk()
        ->assertJsonPath('windows.all_time.links.completed', 1)
        ->assertJsonPath('windows.all_time.money.completed.gbp', 1500);
});

it('lets an agent with a Dodo slot create a Dodo payment without choosing an account', function () { // covers: AC-3, AC-4
    $account = DodoAccount::factory()->create();
    $agent = User::factory()->create();
    $agent->assignRole('agent');
    $agent->paymentAccounts()->create(['currency' => 'gbp', 'provider' => 'dodo', 'account_id' => $account->id]);
    $brand = Brand::factory()->create();
    $rm = RelationshipManager::factory()->create();
    $agent->brands()->attach($brand);
    $agent->relationshipManagers()->attach($rm);

    $this->actingAs($agent)->post('/payments', [
        'brand_id' => $brand->id,
        'relationship_manager_id' => $rm->id,
        'currency' => 'gbp',
        'amount' => '20.00',
        'client_name' => 'Alice',
        'client_email' => 'alice@example.com',
    ])->assertSessionHasNoErrors();

    $payment = Payment::firstOrFail();
    expect($payment->provider->value)->toBe('dodo')->and($payment->dodo_account_id)->toBe($account->id);
});
