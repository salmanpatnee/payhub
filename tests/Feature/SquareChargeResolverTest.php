<?php

use App\Jobs\SendPaymentNotification;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Square\SquareChargeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Square\Core\Pagination\CursorPager;
use Square\Payments\PaymentsClient;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\SquareClient;
use Square\Types\GetPaymentResponse;
use Square\Types\Money;
use Square\Types\Payment as SquarePaymentType;

uses(RefreshDatabase::class);

beforeEach(function () {
    Bus::fake([SendPaymentNotification::class]);
});

function sqPending(array $attributes = []): Payment
{
    return Payment::factory()->square()->create($attributes + [
        'status' => 'pending',
        'amount' => 5000,
        'currency' => 'usd',
        'square_charge_started_at' => now()->subMinutes(10),
    ]);
}

/** A real CursorPager wrapping a single page of results, same object the live SDK returns. */
function squarePager(array $payments): CursorPager
{
    return new CursorPager(
        request: new ListPaymentsRequest,
        getNextPage: fn () => $payments,
        setCursor: function (): void {},
        getNextCursor: fn () => null,
        getItems: fn ($response) => $response,
    );
}

function mockSquareList(array $payments): void
{
    $mockPayments = Mockery::mock(PaymentsClient::class);
    $mockPayments->shouldReceive('list')->andReturn(squarePager($payments));

    $mockSquare = Mockery::mock(SquareClient::class);
    $mockSquare->payments = $mockPayments;

    app()->bind(SquareClient::class, fn () => $mockSquare);
}

function mockSquareGet(?SquarePaymentType $payment): void
{
    $mockPayments = Mockery::mock(PaymentsClient::class);
    $mockPayments->shouldReceive('get')->andReturn(new GetPaymentResponse(['payment' => $payment]));

    $mockSquare = Mockery::mock(SquareClient::class);
    $mockSquare->payments = $mockPayments;

    app()->bind(SquareClient::class, fn () => $mockSquare);
}

it('completes a payment found by reference on the ListPayments path', function () {
    $payment = sqPending();
    $match = new SquarePaymentType([
        'id' => 'sq_found_1', 'status' => 'COMPLETED',
        'referenceId' => $payment->formattedReferenceCode(),
        'amountMoney' => new Money(['amount' => 5000, 'currency' => 'USD']),
        'createdAt' => now()->toIso8601String(),
    ]);
    mockSquareList([$match]);

    $result = app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    expect($result)->toBe('sq_found_1');
    $payment->refresh();
    expect($payment->status)->toBe('completed')
        ->and($payment->square_payment_id)->toBe('sq_found_1')
        ->and($payment->paid_at)->not->toBeNull()
        ->and($payment->square_last_lookup_at)->not->toBeNull();
    Bus::assertDispatchedTimes(SendPaymentNotification::class, 1);
    expect(PaymentAttempt::where('payment_id', $payment->id)->count())->toBe(1);
});

it('fails a payment found as FAILED on the ListPayments path', function () {
    $payment = sqPending();
    $match = new SquarePaymentType([
        'id' => 'sq_found_2', 'status' => 'FAILED',
        'referenceId' => $payment->formattedReferenceCode(),
        'amountMoney' => new Money(['amount' => 5000, 'currency' => 'USD']),
    ]);
    mockSquareList([$match]);

    app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    expect($payment->fresh()->status)->toBe('failed');
    Bus::assertNotDispatched(SendPaymentNotification::class);
});

it('ignores a reference match with a mismatched amount and changes nothing', function () {
    $payment = sqPending();
    $match = new SquarePaymentType([
        'id' => 'sq_wrong_amount', 'status' => 'COMPLETED',
        'referenceId' => $payment->formattedReferenceCode(),
        'amountMoney' => new Money(['amount' => 999, 'currency' => 'USD']),
    ]);
    mockSquareList([$match]);

    $result = app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    expect($result)->toBeNull();
    expect($payment->fresh()->status)->toBe('pending')
        ->and($payment->fresh()->square_payment_id)->toBeNull();
});

it('uses the cheap GetPayment path when square_payment_id is already known', function () {
    $payment = sqPending(['square_payment_id' => 'sq_already_known']);
    $match = new SquarePaymentType([
        'id' => 'sq_already_known', 'status' => 'COMPLETED',
        'amountMoney' => new Money(['amount' => 5000, 'currency' => 'USD']),
    ]);
    mockSquareGet($match);

    app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    expect($payment->fresh()->status)->toBe('completed');
});

it('does nothing when no match is found in the window', function () {
    $payment = sqPending();
    mockSquareList([]);

    expect(app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP))->toBeNull();
    expect($payment->fresh()->status)->toBe('pending');
    expect(PaymentAttempt::count())->toBe(0); // no log row for "still pending"
});

it('never touches an already-completed payment or double-notifies', function () {
    $payment = sqPending(['status' => 'completed', 'square_payment_id' => 'sq_done', 'paid_at' => now()]);
    mockSquareGet(new SquarePaymentType(['id' => 'sq_done', 'status' => 'COMPLETED']));

    expect(app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP))->toBeNull();
    Bus::assertNotDispatched(SendPaymentNotification::class);
});

it('bounds the ListPayments window to the charge attempt and filters by exact amount', function () {
    $startedAt = now()->subMinutes(10);
    $payment = sqPending(['amount' => 4200, 'square_charge_started_at' => $startedAt]);

    $captured = null;
    $mockPayments = Mockery::mock(PaymentsClient::class);
    $mockPayments->shouldReceive('list')
        ->withArgs(function (ListPaymentsRequest $request) use (&$captured) {
            $captured = $request;

            return true;
        })
        ->andReturn(squarePager([]));

    $mockSquare = Mockery::mock(SquareClient::class);
    $mockSquare->payments = $mockPayments;
    app()->bind(SquareClient::class, fn () => $mockSquare);

    app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    expect($captured)->not->toBeNull();
    expect($captured->getTotal())->toBe(4200);
    expect($captured->getBeginTime())->toBe($startedAt->copy()->subMinutes(5)->toIso8601String());
    expect($captured->getEndTime())->toBe($startedAt->copy()->addMinutes(10)->toIso8601String());
});

it('does not create a second attempt row when the sweep runs again after resolving', function () {
    $payment = sqPending();
    $match = new SquarePaymentType([
        'id' => 'sq_dup', 'status' => 'FAILED',
        'referenceId' => $payment->formattedReferenceCode(),
        'amountMoney' => new Money(['amount' => 5000, 'currency' => 'USD']),
    ]);

    mockSquareList([$match]);
    app(SquareChargeResolver::class)->resolve($payment, SquareChargeResolver::SOURCE_SWEEP);

    mockSquareList([$match]);
    app(SquareChargeResolver::class)->resolve($payment->fresh(), SquareChargeResolver::SOURCE_SWEEP);

    expect(PaymentAttempt::where('payment_id', $payment->id)->count())->toBe(1);
});
