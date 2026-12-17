<?php

use App\Models\Payment;
use App\Models\StripeAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

const CUSTOMERS_TOKEN = 'a-customers-test-token';

beforeEach(function () {
    Cache::flush();
    RateLimiter::clear('central-ip');
    config([
        'central.token_hash_current' => hash('sha256', CUSTOMERS_TOKEN),
        'central.token_hash_next' => null,
        'central.require_https' => false,
        'central.deployment_key' => 'payhub-test',
        'central.timezone' => 'Asia/Karachi',
        'central.customers.enabled' => true,
        'app.timezone' => 'UTC',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-10-26 09:00:00', 'UTC'));
});

function customersGet(string $path = 'customers', array $query = [], ?string $token = CUSTOMERS_TOKEN)
{
    return test()->getJson('/api/central/v1/'.$path.($query ? '?'.http_build_query($query) : ''), $token ? ['Authorization' => 'Bearer '.$token] : []);
}

function paidBy(string $email, string $paidAt, array $extra = []): Payment
{
    return Payment::factory()->create(array_merge([
        'status' => 'completed', 'client_email' => $email, 'client_name' => 'Name of '.$email,
        'currency' => 'usd', 'amount' => 100, 'paid_at' => $paidAt,
    ], $extra));
}

it('lists the customers behind the badge with money inside the window only', function () {
    paidBy('new@example.com', '2026-10-26 03:00:00', ['amount' => 1000]);
    paidBy('NEW@example.com ', '2026-10-26 04:00:00', ['amount' => 250, 'client_name' => 'Newer Name']);
    paidBy('old@example.com', '2026-09-01 03:00:00', ['amount' => 9999]);
    paidBy('old@example.com', '2026-10-26 05:00:00', ['currency' => 'gbp', 'amount' => 500]);
    paidBy('gone@example.com', '2026-08-01 03:00:00');
    paidBy('failed@example.com', '2026-10-26 03:00:00', ['status' => 'failed']);
    Payment::factory()->create(['status' => 'completed', 'client_email' => null, 'paid_at' => '2026-10-26 03:00:00']);
    paidBy('deleted@example.com', '2026-10-26 03:00:00')->delete();

    $response = customersGet('customers', ['window' => 'today'])->assertOk();

    $response->assertJsonPath('contract_version', 'v1')
        ->assertJsonPath('window.name', 'today')
        ->assertJsonPath('window.from', '2026-10-26T00:00:00+05:00')
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1])
        // newest last_paid_at first
        ->assertJsonPath('data.0.email', 'old@example.com')
        ->assertJsonPath('data.0.is_new', false)
        ->assertJsonPath('data.0.payments_count', 1)
        ->assertJsonPath('data.0.paid', ['usd' => 0, 'gbp' => 500, 'pkr' => 0])
        ->assertJsonPath('data.0.last_paid_at', '2026-10-26T10:00:00+05:00')
        ->assertJsonPath('data.1.email', 'new@example.com')
        ->assertJsonPath('data.1.name', 'Newer Name')
        ->assertJsonPath('data.1.is_new', true)
        ->assertJsonPath('data.1.payments_count', 2)
        ->assertJsonPath('data.1.paid', ['usd' => 1250, 'gbp' => 0, 'pkr' => 0]);
});

it('has the same totals as the summary badge for every window and type', function () {
    paidBy('a@example.com', '2026-10-26 03:00:00');
    paidBy('b@example.com', '2026-10-20 03:00:00');
    paidBy('b@example.com', '2026-10-26 04:00:00');
    paidBy('c@example.com', '2026-10-05 03:00:00');
    paidBy('c@example.com', '2026-10-06 03:00:00');
    paidBy('d@example.com', '2026-07-01 03:00:00');
    paidBy('d@example.com', '2026-10-10 03:00:00');
    paidBy('e@example.com', '2026-06-01 03:00:00');

    $summary = test()->getJson('/api/central/v1/summary', ['Authorization' => 'Bearer '.CUSTOMERS_TOKEN])->assertOk()->json('windows');

    foreach (['all_time', 'today', 'this_month', 'last_30_days'] as $window) {
        $new = $summary[$window]['customers']['new'];
        $existing = $summary[$window]['customers']['existing'];

        expect(customersGet('customers', ['window' => $window, 'type' => 'all'])->json('meta.total'))->toBe($new + $existing, $window)
            ->and(customersGet('customers', ['window' => $window, 'type' => 'new'])->json('meta.total'))->toBe($new, $window)
            ->and(customersGet('customers', ['window' => $window, 'type' => 'existing'])->json('meta.total'))->toBe($existing, $window);
    }

    expect(customersGet('customers', ['window' => 'all_time', 'type' => 'existing'])->json('data'))->toBe([]);
});

it('defaults to today and all, caps per_page at 100 and pages', function () {
    foreach (range(1, 3) as $i) {
        paidBy("p{$i}@example.com", "2026-10-26 0{$i}:00:00");
    }

    customersGet()->assertOk()->assertJsonPath('window.name', 'today')->assertJsonPath('meta.total', 3);
    customersGet('customers', ['per_page' => 500])->assertOk()->assertJsonPath('meta.per_page', 100);

    $page = customersGet('customers', ['per_page' => 2, 'page' => 2])->assertOk();
    $page->assertJsonPath('meta', ['page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2])
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'p1@example.com');
});

it('rejects bad input with a fixed invalid_request body', function (array $query) {
    customersGet('customers', $query)->assertStatus(422)->assertExactJson(['error' => 'invalid_request']);
})->with([
    [['window' => 'yesterday']],
    [['type' => 'both']],
    [['page' => 0]],
    [['per_page' => 0]],
    [['search' => str_repeat('a', 101)]],
]);

it('searches email or latest name, treats percent and underscore literally, and never changes new or existing', function () {
    paidBy('anna_b@example.com', '2026-10-26 03:00:00', ['client_name' => 'Anna']);
    paidBy('annaxb@example.com', '2026-10-26 04:00:00', ['client_name' => 'Zed 100% Real']);
    paidBy('zoe@example.com', '2026-09-01 03:00:00');
    paidBy('zoe@example.com', '2026-10-26 05:00:00', ['client_name' => 'Zoe Stone']);

    expect(customersGet('customers', ['search' => 'anna_b'])->json('meta.total'))->toBe(1)
        ->and(customersGet('customers', ['search' => '100%'])->json('data.0.email'))->toBe('annaxb@example.com')
        ->and(customersGet('customers', ['search' => 'a%b'])->json('meta.total'))->toBe(0)
        ->and(customersGet('customers', ['search' => 'STONE'])->json('data.0.email'))->toBe('zoe@example.com')
        ->and(customersGet('customers', ['search' => 'zoe'])->json('data.0.is_new'))->toBeFalse();
});

it('is off with 404 until the switch is on, after the https and token checks', function () {
    paidBy('a@example.com', '2026-10-26 03:00:00');

    config(['central.customers.enabled' => false]);
    customersGet()->assertNotFound();
    customersGet('customers', [], null)->assertUnauthorized();

    config(['central.customers.enabled' => true, 'central.require_https' => true]);
    $this->getJson('http://localhost/api/central/v1/customers', ['Authorization' => 'Bearer '.CUSTOMERS_TOKEN])
        ->assertForbidden()->assertExactJson(['error' => 'https_required']);
});

it('rate limits at 30 a minute on its own counter and leaves the summary alone', function () {
    // Each call comes from its own IP, so only the per token counter can stop the 31st.
    $from = fn (int $n) => test()->withServerVariables(['REMOTE_ADDR' => '10.1.0.'.$n]);

    foreach (range(1, 30) as $i) {
        $from($i)->getJson('/api/central/v1/customers', ['Authorization' => 'Bearer '.CUSTOMERS_TOKEN])->assertOk();
    }

    $from(31)->getJson('/api/central/v1/customers', ['Authorization' => 'Bearer '.CUSTOMERS_TOKEN])
        ->assertStatus(429)->assertHeader('Retry-After');
    $from(32)->getJson('/api/central/v1/summary', ['Authorization' => 'Bearer '.CUSTOMERS_TOKEN])->assertOk();
});

it('answers 503 json when the list cannot be built', function () {
    $this->mock(\App\Services\Central\CentralCustomerList::class)->shouldReceive('build')->andThrow(new RuntimeException('db down'));

    customersGet()->assertStatus(503)->assertExactJson(['error' => 'customers_unavailable']);
});

it('writes the endpoint into the audit line and never the search text', function () {
    $captured = [];
    $channel = Mockery::mock();
    $channel->shouldReceive('info')->andReturnUsing(function ($message, $context) use (&$captured) {
        $captured[] = $context;
    });
    Log::shouldReceive('channel')->with('central_audit')->andReturn($channel);

    customersGet('customers', ['search' => 'secret-search'])->assertOk();

    expect($captured[0])->toMatchArray(['endpoint' => 'central.customers.list', 'result' => 'ok'])
        ->and(json_encode($captured))->not->toContain('secret-search')->not->toContain(CUSTOMERS_TOKEN);
});

// ---- history (spec 0021, AC-8 to AC-12) ----

it('returns the customer block and every non deleted payment in any status', function () {
    $done = paidBy('Ann@Example.com ', '2026-10-20 03:00:00', ['amount' => 1500, 'reference_code' => 1234, 'client_name' => 'Ann Old', 'created_at' => '2026-10-20 02:00:00']);
    paidBy('ann@example.com', '2026-10-26 03:00:00', ['amount' => 500, 'currency' => 'gbp', 'client_name' => 'Ann New', 'created_at' => '2026-10-26 02:00:00']);
    Payment::factory()->create(['client_email' => 'ann@example.com', 'status' => 'pending', 'expires_at' => '2026-10-25 00:00:00', 'created_at' => '2026-10-24 00:00:00']);
    Payment::factory()->create(['client_email' => 'ann@example.com', 'status' => 'failed', 'created_at' => '2026-10-23 00:00:00']);
    Payment::factory()->create(['client_email' => 'ann@example.com', 'status' => 'cancelled', 'created_at' => '2026-10-22 00:00:00']);
    Payment::factory()->create(['client_email' => 'ann@example.com', 'status' => 'completed', 'paid_at' => '2026-10-21 00:00:00'])->delete();
    Payment::factory()->create(['client_email' => 'other@example.com', 'status' => 'completed', 'paid_at' => '2026-10-21 00:00:00']);

    $response = customersGet('customers/history', ['email' => ' ANN@example.com '])->assertOk();

    $response->assertJsonPath('customer.email', 'ann@example.com')
        ->assertJsonPath('customer.name', 'Ann New')
        ->assertJsonPath('customer.payments_count', 2)
        ->assertJsonPath('customer.paid', ['usd' => 1500, 'gbp' => 500, 'pkr' => 0])
        ->assertJsonPath('customer.first_paid_at', '2026-10-20T08:00:00+05:00')
        ->assertJsonPath('customer.last_paid_at', '2026-10-26T08:00:00+05:00')
        ->assertJsonPath('payments_total', 5)
        ->assertJsonCount(5, 'payments')
        ->assertJsonPath('payments.0.status', 'completed')
        ->assertJsonPath('payments.1.status', 'pending')
        ->assertJsonPath('payments.1.expired', true)
        ->assertJsonPath('payments.4.reference', '#001234')
        ->assertJsonPath('payments.4.amount', 1500);

    expect(array_keys($response->json('payments.0')))->toBe(['reference', 'brand', 'provider', 'amount', 'currency', 'status', 'expired', 'created_at', 'paid_at', 'attempts_total', 'attempts'])
        ->and($response->getContent())->not->toContain('uuid')->not->toContain('short_code');
});

it('shows the payment account prefix on the history reference, like staff see it, without a query per payment', function () {
    $acme = StripeAccount::factory()->create(['prefix' => 'ACME']);
    paidBy('pre@example.com', '2026-10-20 03:00:00', ['reference_code' => 2001, 'stripe_account_id' => $acme->id, 'created_at' => '2026-10-20 02:00:00']);
    paidBy('pre@example.com', '2026-10-21 03:00:00', ['reference_code' => 2002, 'created_at' => '2026-10-21 02:00:00']);
    foreach (range(1, 5) as $i) {
        paidBy('pre@example.com', '2026-10-22 03:00:00', ['reference_code' => 2002 + $i, 'stripe_account_id' => $acme->id, 'created_at' => "2026-10-22 0{$i}:00:00"]);
    }

    DB::enableQueryLog();
    $response = customersGet('customers/history', ['email' => 'pre@example.com'])->assertOk();
    $accountQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'stripe_accounts'))->count();

    $response->assertJsonPath('payments.0.reference', 'ACME-002007')
        ->assertJsonPath('payments.5.reference', '#002002')
        ->assertJsonPath('payments.6.reference', 'ACME-002001');
    expect($accountQueries)->toBe(1);
});

it('validates the history email and answers 404 for an unknown customer', function () {
    customersGet('customers/history')->assertStatus(422)->assertExactJson(['error' => 'invalid_request']);
    customersGet('customers/history', ['email' => 'not-an-email'])->assertStatus(422)->assertExactJson(['error' => 'invalid_request']);
    customersGet('customers/history', ['email' => 'nobody@example.com'])->assertNotFound()->assertExactJson(['error' => 'customer_not_found']);
});

it('is off until the switch is on for history too, and the audit holds an email hash only', function () {
    config(['central.customers.enabled' => false]);
    customersGet('customers/history', ['email' => 'a@example.com'])->assertNotFound();

    config(['central.customers.enabled' => true]);
    paidBy('a@example.com', '2026-10-26 03:00:00');

    $captured = [];
    $channel = Mockery::mock();
    $channel->shouldReceive('info')->andReturnUsing(function ($message, $context) use (&$captured) {
        $captured[] = $context;
    });
    Log::shouldReceive('channel')->with('central_audit')->andReturn($channel);

    customersGet('customers/history', ['email' => 'A@example.com'])->assertOk();

    expect($captured[0]['endpoint'])->toBe('central.customers.history')
        ->and($captured[0]['email_hash'])->toBe(substr(hash_hmac('sha256', 'a@example.com', config('app.key')), 0, 16))
        ->and(json_encode($captured))->not->toContain('a@example.com');
});

it('builds attempts for every one of the thirteen providers with only fixed fields', function (string $provider, callable $seed) {
    $payment = paidBy('p@example.com', '2026-10-26 03:00:00', ['provider' => $provider]);
    $seed($payment);

    $attempts = customersGet('customers/history', ['email' => 'p@example.com'])->assertOk()->json('payments.0');

    expect($attempts['attempts_total'])->toBeGreaterThanOrEqual(1)
        ->and($attempts['attempts'])->not->toBeEmpty();

    foreach ($attempts['attempts'] as $attempt) {
        expect(array_keys($attempt))->toBe(['at', 'status', 'reason'])
            ->and($attempt['status'])->toBeIn(['succeeded', 'failed', 'pending', 'unclear', 'cancelled'])
            ->and($attempt['reason'])->not->toContain('SECRET-GATEWAY-TEXT')->not->toContain('4242');
    }
})->with(function () {
    $shared = fn (string $status) => fn (Payment $p) => \App\Models\PaymentAttempt::factory()->create([
        'payment_id' => $p->id, 'provider' => $p->provider->value, 'status' => $status,
        'reason' => 'SECRET-GATEWAY-TEXT', 'error_code' => 'card_declined 4242',
    ]);

    return [
        'stripe' => ['stripe', $shared('failed')],
        'revolut' => ['revolut', $shared('succeeded')],
        'square' => ['square', $shared('failed')],
        'viva' => ['viva', $shared('succeeded')],
        'whop' => ['whop', $shared('cancelled')],
        'clover' => ['clover', $shared('failed')],
        'dodo' => ['dodo', $shared('pending')],
        'paddle' => ['paddle', $shared('failed')],
        'mpgs' => ['mpgs', fn (Payment $p) => \App\Models\MpgsChargeAttempt::factory()->create(['payment_id' => $p->id, 'status' => 'declined', 'decline_reason' => 'SECRET-GATEWAY-TEXT'])],
        'authorizenet' => ['authorizenet', fn (Payment $p) => \App\Models\AuthorizenetChargeAttempt::factory()->create(['payment_id' => $p->id, 'status' => 'declined', 'reason' => 'SECRET-GATEWAY-TEXT', 'avs_result' => 'N'])],
        'nmi' => ['nmi', fn (Payment $p) => \App\Models\NmiChargeAttempt::factory()->create(['payment_id' => $p->id, 'status' => '3ds_failed', 'reason' => 'SECRET-GATEWAY-TEXT'])],
        'kurv' => ['kurv', fn (Payment $p) => \App\Models\KurvLookupAttempt::create(['payment_id' => $p->id, 'source' => 'poll', 'outcome' => 'declined', 'reason' => 'SECRET-GATEWAY-TEXT'])],
        'worldpay' => ['worldpay', fn (Payment $p) => \App\Models\WorldpayLookupAttempt::create(['payment_id' => $p->id, 'source' => 'poll', 'outcome' => 'paid', 'reason' => 'SECRET-GATEWAY-TEXT'])],
    ];
});

it('caps attempts at 50 with the real total and skips repeat pending lookups', function () {
    $payment = paidBy('p@example.com', '2026-10-26 03:00:00', ['provider' => 'stripe']);
    \App\Models\PaymentAttempt::factory()->count(60)->sequence(fn ($s) => ['sequence' => $s->index + 1])->create(['payment_id' => $payment->id, 'provider' => 'stripe', 'status' => 'failed']);

    $kurv = paidBy('k@example.com', '2026-10-26 03:00:00', ['provider' => 'kurv']);
    foreach (['pending', 'pending', 'unknown', 'declined', 'paid'] as $outcome) {
        \App\Models\KurvLookupAttempt::create(['payment_id' => $kurv->id, 'source' => 'sweep', 'outcome' => $outcome]);
    }

    $stripe = customersGet('customers/history', ['email' => 'p@example.com'])->assertOk();
    $stripe->assertJsonPath('payments.0.attempts_total', 60)->assertJsonCount(50, 'payments.0.attempts');

    customersGet('customers/history', ['email' => 'k@example.com'])->assertOk()
        ->assertJsonPath('payments.0.attempts_total', 2);
});

it('answers 503 json when the history cannot be built', function () {
    $this->mock(\App\Services\Central\CentralCustomerHistory::class)->shouldReceive('build')->andThrow(new RuntimeException('db down'));

    customersGet('customers/history', ['email' => 'a@example.com'])->assertStatus(503)->assertExactJson(['error' => 'customers_unavailable']);
});

// ---- sample drift (AC-17) ----

function sampleShape(mixed $data): mixed
{
    if (! is_array($data)) {
        return null;
    }
    if (array_is_list($data)) {
        return $data === [] ? [] : [sampleShape($data[0])];
    }
    $keys = [];
    foreach ($data as $key => $value) {
        $keys[$key] = sampleShape($value);
    }
    ksort($keys);

    return $keys;
}

it('keeps the real list reply in step with its sample json', function () {
    paidBy('a@example.com', '2026-10-26 03:00:00');
    $sample = json_decode(file_get_contents(base_path('docs/integrations/central-dashboard-customers-sample.json')), true);

    expect(sampleShape(customersGet()->assertOk()->json()))->toBe(sampleShape($sample));
});

it('keeps the real history reply in step with its sample json', function () {
    $payment = paidBy('a@example.com', '2026-10-26 03:00:00', ['provider' => 'stripe', 'brand_id' => \App\Models\Brand::factory()->create()->id]);
    \App\Models\PaymentAttempt::factory()->create(['payment_id' => $payment->id, 'provider' => 'stripe', 'status' => 'succeeded']);
    $sample = json_decode(file_get_contents(base_path('docs/integrations/central-dashboard-customer-history-sample.json')), true);

    expect(sampleShape(customersGet('customers/history', ['email' => 'a@example.com'])->assertOk()->json()))->toBe(sampleShape($sample));
});
