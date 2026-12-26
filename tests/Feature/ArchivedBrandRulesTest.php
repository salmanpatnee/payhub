<?php

use App\Models\Brand;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\StripeAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['admin', 'agent', 'account'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
});

function archivedPayload(Brand $brand, StripeAccount $account, RelationshipManager $rm): array
{
    return [
        'brand_id' => $brand->id, 'provider' => 'stripe', 'account_id' => $account->id,
        'relationship_manager_id' => $rm->id, 'currency' => 'usd', 'amount' => '25.00',
        'client_name' => 'Alice Smith', 'client_email' => 'alice@example.com', 'service' => 'Web', 'package' => 'standard',
    ];
}

it('does not offer an archived brand on the create form and refuses it on a new payment (AC-10)', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $live = Brand::factory()->create(['name' => 'Live']);
    $old = Brand::factory()->archived()->create(['name' => 'Old']);
    $account = StripeAccount::factory()->create(['is_active' => true]);
    $rm = RelationshipManager::factory()->create();

    $page = $this->actingAs($admin)->get(route('payments.create'))->assertOk()->original->getData()['page'];
    expect(collect($page['props']['brands'])->pluck('id')->all())->toBe([$live->id]);

    $this->actingAs($admin)->post('/payments', archivedPayload($old, $account, $rm))->assertSessionHasErrors('brand_id');
    expect(Payment::count())->toBe(0);
});

it('hides an archived brand from an agent and refuses it even when mapped (AC-10)', function () {
    $agent = User::factory()->create()->assignRole('agent');
    $live = Brand::factory()->create();
    $old = Brand::factory()->archived()->create();
    $agent->brands()->attach([$live->id, $old->id]);
    $rm = RelationshipManager::factory()->create();
    $agent->relationshipManagers()->attach($rm->id);
    $account = StripeAccount::factory()->create(['is_active' => true]);
    $agent->paymentAccounts()->create(['currency' => 'usd', 'provider' => 'stripe', 'account_id' => $account->id]);

    $page = $this->actingAs($agent)->get(route('payments.create'))->assertOk()->original->getData()['page'];
    expect(collect($page['props']['brands'])->pluck('id')->all())->toBe([$live->id]);

    $this->actingAs($agent)->post('/payments', archivedPayload($old, $account, $rm))->assertSessionHasErrors('brand_id');
});

it('gives no default when the default brand is archived (AC-10)', function () {
    $admin = User::factory()->create()->assignRole('admin');
    Brand::factory()->archived()->create(['slug' => 'the-default']);
    config(['payments.defaults.brand' => 'the-default']);

    $page = $this->actingAs($admin)->get(route('payments.create'))->assertOk()->original->getData()['page'];

    expect($page['props']['defaults']['brand_id'] ?? null)->toBeNull();
});

it('still opens, lists and saves an old payment whose brand is archived (AC-11, AC-12)', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $old = Brand::factory()->archived()->create(['name' => 'Old Brand']);
    $other = Brand::factory()->archived()->create();
    $account = StripeAccount::factory()->create(['is_active' => true]);
    $rm = RelationshipManager::factory()->create();
    $payment = Payment::factory()->create(['brand_id' => $old->id, 'stripe_account_id' => $account->id, 'relationship_manager_id' => $rm->id, 'user_id' => $admin->id, 'status' => 'pending', 'currency' => 'usd']);

    $this->actingAs($admin)->get(route('payments.show', $payment))->assertOk();

    $page = $this->actingAs($admin)->get(route('payments.edit', $payment))->assertOk()->original->getData()['page'];
    expect(collect($page['props']['brands'])->pluck('id')->all())->toBe([$old->id]);

    $index = $this->actingAs($admin)->get(route('payments.index'))->assertOk()->original->getData()['page'];
    expect(collect($index['props']['brands'])->pluck('id')->all())->toContain($old->id, $other->id);
    expect($index['props']['payments']['data'][0]['brand_name'])->toBe('Old Brand');

    $payload = archivedPayload($old, $account, $rm) + ['amount' => '30.00'];
    $this->actingAs($admin)->patch(route('payments.update', $payment), $payload)->assertSessionHasNoErrors();
    $this->actingAs($admin)->patch(route('payments.update', $payment), ['brand_id' => $other->id] + $payload)->assertSessionHasErrors('brand_id');
});

it('refuses an archived brand for a new user and keeps an already mapped one on edit (AC-10, AC-11)', function () {
    $admin = User::factory()->create()->assignRole('admin');
    $live = Brand::factory()->create();
    $old = Brand::factory()->archived()->create(['name' => 'Old']);
    $newArchived = Brand::factory()->archived()->create();
    $rm = RelationshipManager::factory()->create();
    $agent = User::factory()->create(['username' => 'ag'])->assignRole('agent');
    $agent->brands()->attach([$live->id, $old->id]);
    $agent->relationshipManagers()->attach($rm->id);

    $create = $this->actingAs($admin)->get(route('admin.users.create'))->assertOk()->original->getData()['page'];
    expect(collect($create['props']['brands'])->pluck('id')->all())->toBe([$live->id]);

    $edit = $this->actingAs($admin)->get(route('admin.users.edit', $agent))->assertOk()->original->getData()['page'];
    $names = collect($edit['props']['brands'])->pluck('name', 'id');
    expect($names->keys()->all())->toContain($live->id, $old->id)->not->toContain($newArchived->id);
    expect($names[$old->id])->toBe('Old (inactive)');

    $base = ['name' => 'Agent', 'username' => 'ag', 'role' => 'agent', 'relationship_manager_ids' => [$rm->id]];
    $this->actingAs($admin)->put(route('admin.users.update', $agent), $base + ['brand_ids' => [$live->id, $old->id]])->assertSessionHasNoErrors();
    expect($agent->brands()->pluck('brands.id')->sort()->values()->all())->toBe([$live->id, $old->id]);

    $this->actingAs($admin)->put(route('admin.users.update', $agent), $base + ['brand_ids' => [$live->id, $newArchived->id]])->assertSessionHasErrors('brand_ids.1');
    $this->actingAs($admin)->post(route('admin.users.store'), ['name' => 'N', 'username' => 'nn', 'password' => 'Password1!', 'role' => 'agent', 'brand_ids' => [$old->id], 'relationship_manager_ids' => [$rm->id]])->assertSessionHasErrors('brand_ids.0');
});
