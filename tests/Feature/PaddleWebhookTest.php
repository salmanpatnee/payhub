<?php

use App\Jobs\SendPaymentNotification;
use App\Models\PaddleAccount;
use App\Models\Payment;
use App\Models\ProcessedPaddleEvent;
use App\Services\Paddle\PaddleClient;
use App\Services\Paddle\PaddleException;
use App\Services\Paddle\PaddleSentry;
use App\Services\Paddle\PaddleTransactionCanceller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

const PADDLE_SECRET = 'pdl_ntfset_feature_secret';

function paddleSign(string $body, ?int $ts = null, string $secret = PADDLE_SECRET): string
{
    $ts ??= time();

    return 'ts='.$ts.';h1='.hash_hmac('sha256', $ts.':'.$body, $secret);
}

function paddlePost(PaddleAccount $account, string $body, ?string $header = null): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];
    $server['HTTP_PADDLE_SIGNATURE'] = $header ?? paddleSign($body);

    return test()->call('POST', "/webhook/paddle/{$account->id}", [], [], [], $server, $body);
}

function paddleEvent(Payment $payment, string $type = 'transaction.completed', array $data = [], string $eventId = 'evt_1'): string
{
    return json_encode([
        'event_id' => $eventId,
        'event_type' => $type,
        'occurred_at' => '2026-12-14T10:00:00Z',
        'data' => array_merge([
            'id' => 'txn_1',
            'currency_code' => strtoupper($payment->currency),
            'details' => ['totals' => ['total' => (string) $payment->amount]],
            'custom_data' => ['payhub_payment_uuid' => $payment->uuid],
        ], $data),
    ]);
}

/** @return array{0: PaddleAccount, 1: Payment} */
function paddlePayment(array $attrs = []): array
{
    $account = PaddleAccount::factory()->create(['webhook_secret' => PADDLE_SECRET]);
    $payment = Payment::factory()->paddle()->create(array_merge([
        'paddle_account_id' => $account->id,
        'amount' => 1234,
        'currency' => 'gbp',
        'status' => 'pending',
    ], $attrs));

    return [$account, $payment];
}

function fakePaddleSentry(): object
{
    $fake = new class extends PaddleSentry
    {
        public array $calls = [];

        public function capture(string $reason, array $context = [], string $level = 'error'): void
        {
            $this->calls[] = $reason;
        }
    };
    app()->instance(PaddleSentry::class, $fake);

    return $fake;
}

// ---- Signature route (AC-11) ----

it('completes the payment for a good signature and notifies', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment))->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe('completed')
        ->and($payment->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-14 10:00:00');
    Bus::assertDispatched(SendPaymentNotification::class);
});

it('answers 401 when no webhook secret is saved', function () {
    [$account, $payment] = paddlePayment();
    $account->forceFill(['webhook_secret' => null])->save();

    paddlePost($account, paddleEvent($payment))->assertStatus(401);
    expect($payment->fresh()->status)->toBe('pending');
});

it('answers 401 for a bad signature, a missing header or a stale timestamp', function () {
    [$account, $payment] = paddlePayment();
    $body = paddleEvent($payment);

    paddlePost($account, $body, 'ts='.time().';h1=deadbeef')->assertStatus(401);
    paddlePost($account, $body, '')->assertStatus(401);
    paddlePost($account, $body, paddleSign($body, time() - 3600))->assertStatus(401);

    expect($payment->fresh()->status)->toBe('pending')
        ->and(ProcessedPaddleEvent::count())->toBe(0);
});

it('answers 404 for an account that does not exist', function () {
    test()->call('POST', '/webhook/paddle/999999', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();
});

it('processes a webhook for a deactivated account', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = paddlePayment();
    $account->update(['is_active' => false]);

    paddlePost($account, paddleEvent($payment))->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

it('answers 200 and changes nothing for a signed body with no event id', function () {
    [$account, $payment] = paddlePayment();

    paddlePost($account, json_encode(['event_type' => 'transaction.completed']))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and(ProcessedPaddleEvent::count())->toBe(0);
});

// ---- Status rules (AC-12, AC-13, AC-14) ----

it('changes nothing for a repeated event id', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = paddlePayment();
    $body = paddleEvent($payment);

    paddlePost($account, $body)->assertOk();
    $paidAt = $payment->fresh()->paid_at;
    paddlePost($account, $body)->assertOk();

    expect(ProcessedPaddleEvent::where('event_id', 'evt_1')->count())->toBe(1)
        ->and($payment->fresh()->paid_at->equalTo($paidAt))->toBeTrue();
    Bus::assertDispatchedTimes(SendPaymentNotification::class, 1);
});

it('leaves the payment pending and raises Sentry on an amount mismatch', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment, 'transaction.completed', ['details' => ['totals' => ['total' => '999']]]))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and($sentry->calls)->toBe(['amount_mismatch']);
});

it('leaves the payment pending on a currency mismatch', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment, 'transaction.completed', ['currency_code' => 'USD']))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and($sentry->calls)->toBe(['amount_mismatch']);
});

it('leaves the payment pending when the total is missing', function () {
    fakePaddleSentry();
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment, 'transaction.completed', ['details' => []]))->assertOk();

    expect($payment->fresh()->status)->toBe('pending');
});

it('never completes a payment on paid, failed, canceled or adjustment events', function (string $type) {
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment, $type))->assertOk();

    expect($payment->fresh()->status)->toBe('pending');
})->with(['transaction.paid', 'transaction.payment_failed', 'transaction.canceled', 'adjustment.created', 'transaction.updated']);

it('ignores an unknown event type but still records its id', function () {
    [$account, $payment] = paddlePayment();

    paddlePost($account, paddleEvent($payment, 'subscription.created'))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and(ProcessedPaddleEvent::where('event_id', 'evt_1')->exists())->toBeTrue();
});

it('raises Sentry for a completed event with no matching payment', function () {
    $sentry = fakePaddleSentry();
    $account = PaddleAccount::factory()->create(['webhook_secret' => PADDLE_SECRET]);
    $body = json_encode(['event_id' => 'evt_x', 'event_type' => 'transaction.completed', 'data' => ['id' => 'txn_none']]);

    paddlePost($account, $body)->assertOk();

    expect($sentry->calls)->toBe(['payment_not_found']);
});

it('finds the payment by transaction id when custom data is missing', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = paddlePayment(['paddle_transaction_id' => 'txn_1']);

    paddlePost($account, paddleEvent($payment, 'transaction.completed', ['custom_data' => []]))->assertOk();

    expect($payment->fresh()->status)->toBe('completed');
});

it('does not complete a payment that belongs to another Paddle account', function () {
    $sentry = fakePaddleSentry();
    [, $payment] = paddlePayment();
    $other = PaddleAccount::factory()->create(['webhook_secret' => PADDLE_SECRET]);

    paddlePost($other, paddleEvent($payment))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and($sentry->calls)->toBe(['wrong_account']);
});

it('does not complete a payment of another provider', function () {
    $sentry = fakePaddleSentry();
    $account = PaddleAccount::factory()->create(['webhook_secret' => PADDLE_SECRET]);
    $payment = Payment::factory()->create(['amount' => 1234, 'currency' => 'gbp', 'status' => 'pending']);

    paddlePost($account, paddleEvent($payment))->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and($sentry->calls)->toBe(['wrong_account']);
});

it('never completes or restores a soft deleted payment', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment();
    $payment->delete();

    paddlePost($account, paddleEvent($payment))->assertOk();

    $payment = Payment::withTrashed()->find($payment->id);
    expect($payment->status)->toBe('pending')
        ->and($payment->trashed())->toBeTrue()
        ->and($sentry->calls)->toBe(['payment_deleted']);
});

it('does not complete a cancelled payment', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment(['status' => 'cancelled']);

    paddlePost($account, paddleEvent($payment))->assertOk();

    expect($payment->fresh()->status)->toBe('cancelled')
        ->and($sentry->calls)->toBe(['payment_cancelled']);
});

it('keeps a completed payment unchanged and raises Sentry for a second success with another transaction id', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment(['status' => 'completed', 'paddle_transaction_id' => 'txn_first', 'paid_at' => '2026-12-01 09:00:00']);

    paddlePost($account, paddleEvent($payment, 'transaction.completed', ['id' => 'txn_second'], 'evt_2'))->assertOk();

    expect($payment->fresh()->status)->toBe('completed')
        ->and($payment->fresh()->paid_at->format('Y-m-d H:i:s'))->toBe('2026-12-01 09:00:00')
        ->and($sentry->calls)->toBe(['duplicate_success']);
});

it('does not alert when the same transaction completes again under a new event id', function () {
    $sentry = fakePaddleSentry();
    [$account, $payment] = paddlePayment(['status' => 'completed', 'paddle_transaction_id' => 'txn_1']);

    paddlePost($account, paddleEvent($payment, 'transaction.completed', [], 'evt_again'))->assertOk();

    expect($sentry->calls)->toBe([]);
});

it('answers 500 and rolls back the dedupe row when the job throws, so a retry is processed', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = paddlePayment();
    $body = paddleEvent($payment);

    app()->instance(PaddleSentry::class, new class extends PaddleSentry
    {
        public function capture(string $reason, array $context = [], string $level = 'error'): void
        {
            throw new RuntimeException('boom');
        }
    });
    // Force the failing path: an amount mismatch calls Sentry, which throws inside the transaction.
    $mismatch = paddleEvent($payment, 'transaction.completed', ['details' => ['totals' => ['total' => '1']]]);

    paddlePost($account, $mismatch)->assertStatus(500);
    expect(ProcessedPaddleEvent::count())->toBe(0);

    app()->forgetInstance(PaddleSentry::class);
    paddlePost($account, $body)->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

// ---- Cancelling a transaction before delete or expiry (AC-8) ----

function fakePaddleCancel(?PaddleException $throw): void
{
    $client = Mockery::mock(PaddleClient::class);
    $call = $client->shouldReceive('cancelTransaction')->once();

    if ($throw !== null) {
        $call->andThrow($throw);
    }

    app()->bind(PaddleClient::class, fn () => $client);
}

it('treats a payment with no transaction as cancelled without calling Paddle', function () {
    [, $payment] = paddlePayment(['paddle_transaction_id' => null]);

    expect((new PaddleTransactionCanceller)->cancel($payment))->toBe(PaddleTransactionCanceller::CANCELLED);
});

it('returns cancelled when Paddle accepts the cancel', function () {
    [, $payment] = paddlePayment(['paddle_transaction_id' => 'txn_1']);
    fakePaddleCancel(null);

    expect((new PaddleTransactionCanceller)->cancel($payment))->toBe(PaddleTransactionCanceller::CANCELLED);
});

it('returns cancelled when the transaction was already cancelled', function () {
    [, $payment] = paddlePayment(['paddle_transaction_id' => 'txn_1']);
    fakePaddleCancel(new PaddleException(PaddleException::API, 'transaction_already_canceled'));

    expect((new PaddleTransactionCanceller)->cancel($payment))->toBe(PaddleTransactionCanceller::CANCELLED);
});

it('returns confirming when Paddle says the transaction is already paid', function () {
    [, $payment] = paddlePayment(['paddle_transaction_id' => 'txn_1']);
    fakePaddleCancel(new PaddleException(PaddleException::API, 'transaction_immutable'));

    expect((new PaddleTransactionCanceller)->cancel($payment))->toBe(PaddleTransactionCanceller::CONFIRMING);
});

it('fails closed and tells Sentry when the call fails', function () {
    $sentry = fakePaddleSentry();
    [, $payment] = paddlePayment(['paddle_transaction_id' => 'txn_1']);
    fakePaddleCancel(new PaddleException(PaddleException::NETWORK));

    expect((new PaddleTransactionCanceller)->cancel($payment, $sentry))->toBe(PaddleTransactionCanceller::FAILED)
        ->and($sentry->calls)->toBe(['cancel_failed']);
});
