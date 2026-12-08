<?php

use App\Models\Brand;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\StripeAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
});

// DASH-01: Admin can view all payments across all brands
it('admin can view all payments across all brands', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand1 = Brand::factory()->create();
    $brand2 = Brand::factory()->create();
    $account1 = StripeAccount::factory()->create();
    $account2 = StripeAccount::factory()->create();

    Payment::factory()->for($brand1)->for($account1, 'stripeAccount')->create();
    Payment::factory()->for($brand2)->for($account2, 'stripeAccount')->create();

    $this->actingAs($admin)
        ->get(route('payments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 2));
});

// DASH-04: Payment list includes required columns
it('payment list includes required columns', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand = Brand::factory()->create(['name' => 'Test Brand']);
    $account = StripeAccount::factory()->create(['account_name' => 'Test Account']);

    Payment::factory()
        ->for($brand)
        ->for($account, 'stripeAccount')
        ->create([
            'amount' => 5000,
            'currency' => 'usd',
            'status' => 'pending',
            'client_email' => 'client@example.com',
        ]);

    $this->actingAs($admin)
        ->get(route('payments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.amount', 5000)
            ->where('payments.data.0.currency', 'usd')
            ->where('payments.data.0.brand_name', 'Test Brand')
            ->where('payments.data.0.status', 'pending')
            ->where('payments.data.0.client_email', 'client@example.com')
            ->has('payments.data.0.created_at')
        );
});

// DASH-02: Admin can filter payments by status
it('admin can filter payments by status', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['status' => 'completed']);
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['status' => 'pending']);

    $this->actingAs($admin)
        ->get(route('payments.index', ['status' => 'completed']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.status', 'completed')
        );
});

// DASH-02: Admin can filter payments by brand
it('admin can filter payments by brand', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand1 = Brand::factory()->create();
    $brand2 = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand1)->for($account, 'stripeAccount')->create();
    Payment::factory()->for($brand2)->for($account, 'stripeAccount')->create();

    $this->actingAs($admin)
        ->get(route('payments.index', ['brand_id' => $brand1->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.brand_name', $brand1->name)
        );
});

// DASH-02: Admin can filter payments by provider
it('admin can filter payments by provider', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create();
    Payment::factory()->for($brand)->revolut()->create();

    $this->actingAs($admin)
        ->get(route('payments.index', ['provider' => 'stripe']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.provider', 'stripe')
        );
});

// DASH-02: Admin can filter payments by date range
it('admin can filter payments by date range', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['created_at' => now()->subDays(10)]);
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['created_at' => now()]);

    $yesterday = now()->subDay()->toDateString();

    $this->actingAs($admin)
        ->get(route('payments.index', ['from' => $yesterday]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 1));
});

// DASH-02: Admin sees brands and accounts props for filter dropdowns
it('admin sees brands and accounts props for filters', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    Brand::factory()->create();
    StripeAccount::factory()->create(['is_active' => true]);

    $this->actingAs($admin)
        ->get(route('payments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('brands')
            ->has('countries')
            ->where('isAdmin', true)
        );
});

// DASH-03: User only sees own payments regardless of status filter
it('user only sees own payments regardless of status filter', function () {
    $user1 = User::factory()->create();
    $user1->syncRoles(['user']);

    $user2 = User::factory()->create();
    $user2->syncRoles(['user']);

    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create([
        'user_id' => $user1->id,
        'status' => 'completed',
    ]);
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create([
        'user_id' => $user2->id,
        'status' => 'completed',
    ]);

    $this->actingAs($user1)
        ->get(route('payments.index', ['status' => 'completed']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 1));
});

// DASH-03: User does not receive brands or accounts props
it('user does not receive brands or accounts props', function () {
    $user = User::factory()->create();
    $user->syncRoles(['user']);

    $this->actingAs($user)
        ->get(route('payments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isAdmin', false)
            ->where('brands', [])
        );
});

it('excludes inactive RMs from the payments index filter dropdown by default', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $activeRm = RelationshipManager::factory()->create(['name' => 'Active RM']);
    $inactiveRm = RelationshipManager::factory()->inactive()->create(['name' => 'Retired RM']);

    $this->actingAs($admin)
        ->get(route('payments.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('relationshipManagers', fn ($rms) => collect($rms)->contains('id', $activeRm->id)
                && collect($rms)->doesntContain('id', $inactiveRm->id))
        );
});

it('keeps the currently-filtered inactive RM visible in the payments index filter dropdown', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $inactiveRm = RelationshipManager::factory()->inactive()->create(['name' => 'Retired RM']);

    $this->actingAs($admin)
        ->get(route('payments.index', ['relationship_manager_id' => $inactiveRm->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('relationshipManagers', fn ($rms) => collect($rms)->contains('id', $inactiveRm->id))
        );
});

// DASH-02: Filters prop is returned matching query params
it('filters prop is returned matching query params', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    $this->actingAs($admin)
        ->get(route('payments.index', ['status' => 'pending', 'from' => '2026-01-01']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.status', 'pending')
            ->where('filters.from', '2026-01-01')
        );
});

it('filters the payments list by country and shows the country name', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    Payment::factory()->create(['country' => 'GB', 'client_name' => 'Uk Client']);
    Payment::factory()->create(['country' => 'US', 'client_name' => 'Us Client']);

    $this->actingAs($admin)
        ->get(route('payments.index', ['country' => 'GB']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('payments.data', 1)
            ->where('payments.data.0.country_name', 'United Kingdom')
        );
});

it('finds payments by amount in the search box', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);

    Payment::factory()->create(['amount' => 100000, 'client_name' => 'Big Spender']);
    Payment::factory()->create(['amount' => 5000, 'client_name' => 'Small Spender']);

    foreach (['1000', '1000.00', '$1,000.00', 'USD 1000'] as $term) {
        $this->actingAs($admin)
            ->get(route('payments.index', ['search' => $term]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.client_name', 'Big Spender')
            );
    }
});

// "Received in this period": same rule as the dashboard (paid day, completed only).
it('received filter uses the paid day and only completed payments', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);
    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    // Created long ago, paid today: counts when received is on.
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create([
        'status' => 'completed', 'created_at' => now()->subDays(20), 'paid_at' => now(),
    ]);
    // Created today but still pending: never counts when received is on.
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create([
        'status' => 'pending', 'created_at' => now(), 'paid_at' => null,
    ]);

    $range = ['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()];

    $this->actingAs($admin)
        ->get(route('payments.index', $range))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 1)->where('payments.data.0.status', 'pending'));

    $this->actingAs($admin)
        ->get(route('payments.index', $range + ['received' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 1)->where('payments.data.0.status', 'completed')->where('filters.received', '1'));
});

it('received filter does nothing without a date range', function () {
    $admin = User::factory()->create();
    $admin->syncRoles(['admin']);
    $brand = Brand::factory()->create();
    $account = StripeAccount::factory()->create();

    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['status' => 'pending']);
    Payment::factory()->for($brand)->for($account, 'stripeAccount')->create(['status' => 'completed', 'paid_at' => now()]);

    $this->actingAs($admin)
        ->get(route('payments.index', ['received' => 1]))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('payments.data', 2));
});
