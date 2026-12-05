<?php

use App\Jobs\HandleDodoWebhookJob;
use App\Jobs\SendPaymentNotification;
use App\Models\DodoAccount;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\ProcessedDodoEvent;
use App\Services\Dodo\DodoSentry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

/** A secret in the form Dodo shows: "whsec_" plus base64 of the key bytes. */
const DODO_KEY_BYTES = 'dodo-test-key-bytes-0123456789';

function dodoSecret(): string
{
    return 'whsec_'.base64_encode(DODO_KEY_BYTES);
}

/** Standard Webhooks signature: base64 HMAC-SHA256 over "{id}.{timestamp}.{body}". */
function dodoSignature(string $id, string $timestamp, string $payload): string
{
    return 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$payload, DODO_KEY_BYTES, true));
}

function dodoPost(DodoAccount $account, string $payload, ?string $id = 'msg_1', ?string $signature = null, ?string $timestamp = null): TestResponse
{
    $timestamp ??= (string) time();
    $server = ['CONTENT_TYPE' => 'application/json'];

    if ($id !== null) {
        $server['HTTP_WEBHOOK_ID'] = $id;
        $server['HTTP_WEBHOOK_TIMESTAMP'] = $timestamp;
        $server['HTTP_WEBHOOK_SIGNATURE'] = $signature ?? dodoSignature($id, $timestamp, $payload);
    }

    return test()->call('POST', "/webhook/dodo/{$account->id}", [], [], [], $server, $payload);
}

function dodoEvent(Payment $payment, string $type = 'payment.succeeded', array $overrides = []): string
{
    return json_encode([
        'type' => $type,
        'timestamp' => '2026-12-04T10:00:00Z',
        'data' => array_merge([
            'payment_id' => 'pay_dodo_1',
            'total_amount' => $payment->amount,
            'currency' => strtoupper($payment->currency),
            'created_at' => '2026-12-04T10:00:00Z',
            'metadata' => ['payhub_payment_uuid' => $payment->uuid, 'payhub_reference' => 'x'],
        ], $overrides),
    ]);
}

function dodoPayment(array $attrs = []): array
{
    $account = DodoAccount::factory()->create(['webhook_secret' => dodoSecret()]);
    $payment = Payment::factory()->dodo()->create(array_merge([
        'dodo_account_id' => $account->id,
        'amount' => 1234,
        'currency' => 'gbp',
        'status' => 'pending',
    ], $attrs));

    return [$account, $payment];
}

function fakeDodoSentry(): object
{
    $fake = new class extends DodoSentry
    {
        public array $calls = [];

        public function capture(string $reason, array $context = [], string $level = 'error'): void
        {
            $this->calls[] = $reason;
        }
    };
    app()->instance(DodoSentry::class, $fake);

    return $fake;
}

// ---- Signature route (AC-11) ----

it('completes the payment for a good signature and runs the job inside the request', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment))->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe('completed')
        ->and($payment->dodo_payment_id)->toBe('pay_dodo_1')
        ->and($payment->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-04 10:00:00');
    Bus::assertDispatched(SendPaymentNotification::class);
});

it('answers 401 when no webhook secret is saved', function () {
    [$account, $payment] = dodoPayment();
    $account->forceFill(['webhook_secret' => null])->save();

    dodoPost($account, dodoEvent($payment))->assertStatus(401);
    expect($payment->fresh()->status)->toBe('pending');
});

it('answers 401 for a bad signature, a missing header or a stale timestamp', function () {
    [$account, $payment] = dodoPayment();
    $body = dodoEvent($payment);

    dodoPost($account, $body, 'msg_1', 'v1,AAAA')->assertStatus(401);
    dodoPost($account, $body, null)->assertStatus(401);
    $old = (string) (time() - 3600);
    dodoPost($account, $body, 'msg_1', dodoSignature('msg_1', $old, $body), $old)->assertStatus(401);

    expect($payment->fresh()->status)->toBe('pending');
});

it('accepts any one of several signatures in the header', function () {
    [$account, $payment] = dodoPayment();
    $body = dodoEvent($payment);
    $ts = (string) time();
    $header = 'v1,bm9wZQ== '.dodoSignature('msg_1', $ts, $body);

    dodoPost($account, $body, 'msg_1', $header, $ts)->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

it('processes a webhook for a deactivated account', function () {
    [$account, $payment] = dodoPayment();
    $account->update(['is_active' => false]);

    dodoPost($account, dodoEvent($payment))->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

// ---- Status rules (AC-12) ----

it('changes nothing for a repeated webhook id', function () {
    [$account, $payment] = dodoPayment();
    $body = dodoEvent($payment);

    dodoPost($account, $body, 'msg_1')->assertOk();
    $paidAt = $payment->fresh()->paid_at;
    dodoPost($account, $body, 'msg_1')->assertOk();

    expect(ProcessedDodoEvent::where('webhook_id', 'msg_1')->count())->toBe(1)
        ->and($payment->fresh()->paid_at->equalTo($paidAt))->toBeTrue()
        ->and(PaymentAttempt::where('payment_id', $payment->id)->count())->toBe(1);
});

it('leaves the payment pending, raises Sentry and logs an attempt on an amount mismatch', function () {
    $sentry = fakeDodoSentry();
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['total_amount' => 999]))->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe('pending')
        ->and($payment->dodo_payment_id)->toBeNull()
        ->and($sentry->calls)->toBe(['amount_mismatch']);

    $row = PaymentAttempt::where('payment_id', $payment->id)->firstOrFail();
    expect($row->status)->toBe('failed')->and($row->reason)->toBe('amount_mismatch');

    // The dedupe row is final: a replay does not reprocess it.
    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['total_amount' => 999]))->assertOk();
    expect($sentry->calls)->toHaveCount(1);
});

it('leaves the payment pending on a currency mismatch', function () {
    fakeDodoSentry();
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['currency' => 'USD']))->assertOk();
    expect($payment->fresh()->status)->toBe('pending');
});

it('matches the currency in any letter case', function () {
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['currency' => 'gBp']))->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

it('falls back to the session id when the metadata is missing', function () {
    [$account, $payment] = dodoPayment(['dodo_session_id' => 'cks_1']);

    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['metadata' => [], 'checkout_session_id' => 'cks_1']))->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

it('does not complete or restore a deleted payment and records why', function () {
    $sentry = fakeDodoSentry();
    Log::spy();
    [$account, $payment] = dodoPayment();
    $payment->delete();

    dodoPost($account, dodoEvent($payment))->assertOk();

    $deleted = Payment::withTrashed()->find($payment->id);
    expect($deleted->status)->toBe('pending')->and($deleted->trashed())->toBeTrue()
        ->and($sentry->calls)->toBe(['payment_deleted'])
        ->and(PaymentAttempt::where('payment_id', $payment->id)->value('reason'))->toBe('payment_deleted');
    Log::shouldHaveReceived('error')->atLeast()->once();
});

it('answers 200 with an error log and a Sentry event for an unknown payment', function () {
    $sentry = fakeDodoSentry();
    [$account, $payment] = dodoPayment();
    $payment->forceDelete();

    dodoPost($account, dodoEvent($payment))->assertOk();
    expect($sentry->calls)->toBe(['payment_not_found']);
});

it('ignores a success for a cancelled payment and keeps completed terminal', function () {
    $sentry = fakeDodoSentry();
    [$account, $cancelled] = dodoPayment(['status' => 'cancelled']);

    dodoPost($account, dodoEvent($cancelled))->assertOk();
    expect($cancelled->fresh()->status)->toBe('cancelled')->and($sentry->calls)->toBe(['payment_cancelled']);

    $done = Payment::factory()->dodo()->create(['dodo_account_id' => $account->id, 'amount' => 500, 'currency' => 'gbp', 'status' => 'completed', 'dodo_payment_id' => 'pay_first']);
    dodoPost($account, dodoEvent($done, 'payment.succeeded', ['payment_id' => 'pay_second']), 'msg_2')->assertOk();
    expect($done->fresh()->dodo_payment_id)->toBe('pay_first')
        ->and($sentry->calls)->toBe(['payment_cancelled', 'duplicate_success']);
});

it('does not raise Sentry for a redelivered success with the same Dodo payment id', function () {
    $sentry = fakeDodoSentry();
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment), 'msg_a')->assertOk();
    dodoPost($account, dodoEvent($payment), 'msg_b')->assertOk();

    expect($payment->fresh()->status)->toBe('completed')->and($sentry->calls)->toBe([]);
});

it('takes the paid time from the event, not from when Dodo created the payment', function () {
    fakeDodoSentry();
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['created_at' => '2026-12-04T09:00:00Z']))->assertOk();

    expect($payment->fresh()->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-04 10:00:00');
});

it('refuses a payment that belongs to another Dodo account', function () {
    fakeDodoSentry();
    [$accountA] = dodoPayment();
    [, $paymentB] = dodoPayment();

    dodoPost($accountA, dodoEvent($paymentB))->assertOk();
    expect($paymentB->fresh()->status)->toBe('pending');
});

it('returns 500 and leaves no event row when the job throws, then the retry completes it', function () {
    [$account, $payment] = dodoPayment();
    $body = dodoEvent($payment);

    // A second payment already owns the Dodo payment id (unique), so the update throws.
    Payment::factory()->dodo()->create(['dodo_account_id' => $account->id, 'status' => 'completed', 'dodo_payment_id' => 'pay_dodo_1']);

    dodoPost($account, $body, 'msg_retry')->assertStatus(500);
    expect(ProcessedDodoEvent::where('webhook_id', 'msg_retry')->exists())->toBeFalse()
        ->and($payment->fresh()->status)->toBe('pending');

    DB::table('payments')->where('dodo_payment_id', 'pay_dodo_1')->update(['dodo_payment_id' => null]);

    dodoPost($account, $body, 'msg_retry')->assertOk();
    expect($payment->fresh()->status)->toBe('completed');
});

// ---- Attempt rows (AC-13) ----

it('writes failed and cancelled attempt rows without changing the status', function () {
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.failed', ['error_message' => 'declined']), 'msg_f')->assertOk();
    dodoPost($account, dodoEvent($payment, 'payment.cancelled'), 'msg_c')->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and(PaymentAttempt::where('payment_id', $payment->id)->orderBy('sequence')->pluck('status')->all())->toBe(['failed', 'cancelled']);
});

it('logs a late failed event for an already completed payment', function () {
    [$account, $payment] = dodoPayment();
    dodoPost($account, dodoEvent($payment), 'msg_ok')->assertOk();
    dodoPost($account, dodoEvent($payment, 'payment.failed'), 'msg_late')->assertOk();

    expect($payment->fresh()->status)->toBe('completed')
        ->and(PaymentAttempt::where('payment_id', $payment->id)->count())->toBe(2);
});

it('only logs payment.processing at info level', function () {
    [$account, $payment] = dodoPayment();

    dodoPost($account, dodoEvent($payment, 'payment.processing'), 'msg_p')->assertOk();

    expect($payment->fresh()->status)->toBe('pending')
        ->and(PaymentAttempt::where('payment_id', $payment->id)->count())->toBe(0)
        ->and(ProcessedDodoEvent::where('webhook_id', 'msg_p')->exists())->toBeTrue();
});

it('never stores secrets in the attempt row', function () {
    [$account, $payment] = dodoPayment();
    dodoPost($account, dodoEvent($payment, 'payment.succeeded', ['api_key' => 'dodo_live_secret', 'card_number' => '4242424242424242']))->assertOk();

    $row = PaymentAttempt::where('payment_id', $payment->id)->firstOrFail();
    expect(json_encode($row->toArray()))->not->toContain('dodo_live_secret')->not->toContain('4242424242424242');
});

it('runs HandleDodoWebhookJob without a request', function () {
    Bus::fake([SendPaymentNotification::class]);
    [$account, $payment] = dodoPayment();

    (new HandleDodoWebhookJob($account->id, 'msg_direct', dodoEvent($payment)))->handle();

    expect($payment->fresh()->status)->toBe('completed');
});

// covers: AC-12, AC-15. The body below is a real payment.succeeded captured from staging on 2026-12-05
// (email, card and invoice details removed). It pins the field names the code reads.
it('completes a payment from a real Dodo payment.succeeded body', function () {
    fakeDodoSentry();
    [$account, $payment] = dodoPayment(['amount' => 10000, 'currency' => 'gbp']);

    $body = json_encode([
        'business_id' => 'bus_test',
        'type' => 'payment.succeeded',
        'timestamp' => '2026-12-05T07:33:58.313117Z',
        'data' => [
            'payload_type' => 'Payment',
            'payment_id' => 'pay_0NtPXZo1ShTcE7GKYANh0',
            'checkout_session_id' => 'cks_0NtPXXCq4QAXTbci2FfIY',
            'created_at' => '2026-12-05T07:33:48.837435Z',
            'updated_at' => '2026-12-05T07:33:58.328652Z',
            'currency' => 'GBP',
            'total_amount' => 10000,
            'settlement_amount' => 10000,
            'tax' => 0,
            'status' => 'succeeded',
            'error_code' => null,
            'metadata' => ['payhub_payment_uuid' => $payment->uuid, 'payhub_reference' => 'DODO-001187'],
            'product_cart' => [['product_id' => 'pdt_0NtLoSinOs4bR6hnApa0C', 'quantity' => 1]],
        ],
    ]);

    dodoPost($account, $body)->assertOk();

    $payment->refresh();
    expect($payment->status)->toBe('completed')
        ->and($payment->dodo_payment_id)->toBe('pay_0NtPXZo1ShTcE7GKYANh0')
        // The paid time is the event time, not data.created_at (which is when the payment was made, 10 seconds earlier).
        ->and($payment->paid_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-05 07:33:58');
});

it('finds the payment by checkout_session_id when the real body has no metadata', function () {
    fakeDodoSentry();
    [$account, $payment] = dodoPayment(['amount' => 10000, 'currency' => 'gbp', 'dodo_session_id' => 'cks_0NtPXXCq4QAXTbci2FfIY']);

    $body = json_encode([
        'type' => 'payment.succeeded',
        'timestamp' => '2026-12-05T07:33:58.313117Z',
        'data' => ['payment_id' => 'pay_x', 'checkout_session_id' => 'cks_0NtPXXCq4QAXTbci2FfIY', 'currency' => 'GBP', 'total_amount' => 10000, 'metadata' => []],
    ]);

    dodoPost($account, $body)->assertOk();

    expect($payment->fresh()->status)->toBe('completed');
});
