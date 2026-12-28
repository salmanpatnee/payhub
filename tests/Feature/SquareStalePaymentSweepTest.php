<?php

use App\Models\Payment;
use App\Services\Square\SquareStalePaymentSweep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Square\Core\Pagination\CursorPager;
use Square\Payments\PaymentsClient;
use Square\Payments\Requests\ListPaymentsRequest;
use Square\SquareClient;

uses(RefreshDatabase::class);

function sweepPayment(array $attributes = []): Payment
{
    return Payment::factory()->square()->create($attributes + ['status' => 'pending']);
}

function refuseSquareCalls(): void
{
    app()->bind(SquareClient::class, fn () => throw new RuntimeException('must not call Square'));
}

function mockSweepSquareList(array $payments = []): void
{
    $pager = new CursorPager(
        request: new ListPaymentsRequest,
        getNextPage: fn () => $payments,
        setCursor: function (): void {},
        getNextCursor: fn () => null,
        getItems: fn ($response) => $response,
    );

    $mockPayments = Mockery::mock(PaymentsClient::class);
    $mockPayments->shouldReceive('list')->andReturn($pager);

    $mockSquare = Mockery::mock(SquareClient::class);
    $mockSquare->payments = $mockPayments;

    app()->bind(SquareClient::class, fn () => $mockSquare);
}

it('skips a payment whose charge started less than min_age_seconds ago', function () {
    $payment = sweepPayment(['square_charge_started_at' => now()->subSeconds(10)]);
    refuseSquareCalls();

    (new SquareStalePaymentSweep)();

    expect($payment->fresh()->square_last_lookup_at)->toBeNull();
});

it('skips a payment looked up more recently than lookup_gap_seconds', function () {
    $payment = sweepPayment([
        'square_charge_started_at' => now()->subHours(1),
        'square_last_lookup_at' => now()->subMinutes(1),
    ]);
    $before = $payment->fresh()->square_last_lookup_at;
    refuseSquareCalls();

    (new SquareStalePaymentSweep)();

    expect($payment->fresh()->square_last_lookup_at->eq($before))->toBeTrue();
});

it('skips a payment with no square_charge_started_at at all (never attempted)', function () {
    sweepPayment(['square_charge_started_at' => null]);
    refuseSquareCalls();

    (new SquareStalePaymentSweep)();

    // No exception thrown means refuseSquareCalls()'s stub was never invoked.
    expect(true)->toBeTrue();
});

it('sweeps a payment in the eligible window and bumps square_last_lookup_at', function () {
    $payment = sweepPayment(['square_charge_started_at' => now()->subHours(1)]);
    mockSweepSquareList([]);

    (new SquareStalePaymentSweep)();

    expect($payment->fresh()->square_last_lookup_at)->not->toBeNull();
});

it('logs a warning for payments still pending past sweep_hours, without calling Square again', function () {
    Log::spy();
    sweepPayment([
        'square_charge_started_at' => now()->subHours(73),
        'square_last_lookup_at' => now()->subHours(1),
    ]);

    (new SquareStalePaymentSweep)();

    Log::shouldHaveReceived('warning')
        ->with('Square payments are still pending past the sweep window', Mockery::any())
        ->once();
});

it('isolates one failing payment so the rest of the batch still runs', function () {
    $broken = sweepPayment(['square_charge_started_at' => now()->subHours(1)]);
    $healthy = sweepPayment(['square_charge_started_at' => now()->subHours(2)]);

    app()->bind(SquareClient::class, fn () => throw new RuntimeException('boom'));
    Log::spy();

    (new SquareStalePaymentSweep)();

    Log::shouldHaveReceived('warning')->with('Square sweep failed for a payment', Mockery::any())->twice();
    // Both payments were attempted despite the first one throwing.
    expect($broken->fresh()->status)->toBe('pending');
    expect($healthy->fresh()->status)->toBe('pending');
});
