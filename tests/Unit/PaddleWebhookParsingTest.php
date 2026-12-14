<?php

use App\Services\Paddle\PaddleException;
use App\Services\Paddle\PaddleWebhookPayload;
use App\Services\Paddle\PaddleWebhookSignature;

const PADDLE_UNIT_SECRET = 'pdl_ntfset_unit_secret';

function paddleHeader(string $body, int $ts, string $secret = PADDLE_UNIT_SECRET): string
{
    return 'ts='.$ts.';h1='.hash_hmac('sha256', $ts.':'.$body, $secret);
}

// ---- Signature (AC-11) ----

it('accepts a correctly signed body', function () {
    $now = 1_800_000_000;

    expect(PaddleWebhookSignature::isValid('{"a":1}', paddleHeader('{"a":1}', $now), PADDLE_UNIT_SECRET, $now))->toBeTrue();
});

it('rejects a body changed after signing', function () {
    $now = 1_800_000_000;

    expect(PaddleWebhookSignature::isValid('{"a":2}', paddleHeader('{"a":1}', $now), PADDLE_UNIT_SECRET, $now))->toBeFalse();
});

it('rejects a signature made with another secret', function () {
    $now = 1_800_000_000;

    expect(PaddleWebhookSignature::isValid('{}', paddleHeader('{}', $now, 'other'), PADDLE_UNIT_SECRET, $now))->toBeFalse();
});

it('rejects an empty or missing secret and an empty header', function () {
    $now = 1_800_000_000;
    $header = paddleHeader('{}', $now);

    expect(PaddleWebhookSignature::isValid('{}', $header, null, $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', $header, '', $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', '', PADDLE_UNIT_SECRET, $now))->toBeFalse();
});

it('rejects a timestamp outside the tolerance window, in either direction', function () {
    $now = 1_800_000_000;

    expect(PaddleWebhookSignature::isValid('{}', paddleHeader('{}', $now - 301), PADDLE_UNIT_SECRET, $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', paddleHeader('{}', $now + 301), PADDLE_UNIT_SECRET, $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', paddleHeader('{}', $now - 300), PADDLE_UNIT_SECRET, $now))->toBeTrue();
});

it('rejects a header with no ts, no h1 or a non numeric ts', function () {
    $now = 1_800_000_000;
    $hash = hash_hmac('sha256', $now.':{}', PADDLE_UNIT_SECRET);

    expect(PaddleWebhookSignature::isValid('{}', 'h1='.$hash, PADDLE_UNIT_SECRET, $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', 'ts='.$now, PADDLE_UNIT_SECRET, $now))->toBeFalse()
        ->and(PaddleWebhookSignature::isValid('{}', 'ts=abc;h1='.$hash, PADDLE_UNIT_SECRET, $now))->toBeFalse();
});

it('accepts when any one of several h1 values matches', function () {
    $now = 1_800_000_000;
    $good = hash_hmac('sha256', $now.':{}', PADDLE_UNIT_SECRET);

    expect(PaddleWebhookSignature::isValid('{}', "ts={$now};h1=deadbeef;h1={$good}", PADDLE_UNIT_SECRET, $now))->toBeTrue();
});

// ---- Payload ----

it('returns null for a body that is not a JSON object', function () {
    expect(PaddleWebhookPayload::fromRawBody('not json'))->toBeNull()
        ->and(PaddleWebhookPayload::fromRawBody('"text"'))->toBeNull();
});

it('reads the event id, type, transaction id, uuid, currency and total', function () {
    $payload = PaddleWebhookPayload::fromRawBody(json_encode([
        'event_id' => 'evt_1',
        'event_type' => 'transaction.completed',
        'occurred_at' => '2026-12-14T10:00:00Z',
        'data' => [
            'id' => 'txn_1',
            'currency_code' => 'GBP',
            'details' => ['totals' => ['total' => '1234']],
            'custom_data' => ['payhub_payment_uuid' => 'uuid-1'],
        ],
    ]));

    expect($payload->eventId())->toBe('evt_1')
        ->and($payload->eventType())->toBe('transaction.completed')
        ->and($payload->transactionId())->toBe('txn_1')
        ->and($payload->paymentUuid())->toBe('uuid-1')
        ->and($payload->currency())->toBe('gbp')
        ->and($payload->total())->toBe(1234)
        ->and($payload->occurredAt()->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-14 10:00:00');
});

it('takes the transaction id from data.transaction_id on adjustment events', function () {
    $payload = new PaddleWebhookPayload([
        'event_type' => 'adjustment.created',
        'data' => ['id' => 'adj_1', 'transaction_id' => 'txn_9'],
    ]);

    expect($payload->isAdjustment())->toBeTrue()
        ->and($payload->transactionId())->toBe('txn_9');
});

it('returns null for a total that is missing, decimal, negative or not a number', function (mixed $total) {
    $payload = new PaddleWebhookPayload(['data' => ['details' => ['totals' => ['total' => $total]]]]);

    expect($payload->total())->toBeNull();
})->with(['12.34', '-5', 'abc', '', null]);

it('returns null for missing fields instead of throwing', function () {
    $payload = new PaddleWebhookPayload([]);

    expect($payload->eventId())->toBeNull()
        ->and($payload->eventType())->toBeNull()
        ->and($payload->transactionId())->toBeNull()
        ->and($payload->paymentUuid())->toBeNull()
        ->and($payload->currency())->toBeNull()
        ->and($payload->total())->toBeNull()
        ->and($payload->occurredAt())->toBeNull()
        ->and($payload->lastPaymentErrorCode())->toBeNull()
        ->and($payload->data())->toBe([]);
});

it('returns null occurredAt for an unparseable time', function () {
    expect((new PaddleWebhookPayload(['occurred_at' => 'not a time at all']))->occurredAt())->toBeNull();
});

it('picks the error code of the newest payment attempt whatever the list order', function () {
    $attempts = [
        ['created_at' => '2026-12-14T10:00:00Z', 'error_code' => 'declined'],
        ['created_at' => '2026-12-14T10:05:00Z', 'error_code' => null],
        ['created_at' => '2026-12-14T09:00:00Z', 'error_code' => 'old'],
    ];

    expect((new PaddleWebhookPayload(['data' => ['payments' => $attempts]]))->lastPaymentErrorCode())->toBeNull()
        ->and((new PaddleWebhookPayload(['data' => ['payments' => array_reverse([
            ['created_at' => '2026-12-14T10:00:00Z', 'error_code' => 'declined'],
            ['created_at' => '2026-12-14T09:00:00Z', 'error_code' => 'old'],
        ])]]))->lastPaymentErrorCode())->toBe('declined');
});

// ---- Exception classification (AC-8) ----

it('classifies already cancelled apart from not cancellable', function () {
    $already = new PaddleException(PaddleException::API, 'transaction_already_canceled');
    $paid = new PaddleException(PaddleException::API, 'transaction_immutable');

    expect($already->isAlreadyCancelled())->toBeTrue()
        ->and($already->isNotCancellable())->toBeFalse()
        ->and($paid->isNotCancellable())->toBeTrue()
        ->and($paid->isAlreadyCancelled())->toBeFalse();
});

it('never treats a network failure as cancellable or already cancelled', function () {
    $network = new PaddleException(PaddleException::NETWORK, 'transaction_already_canceled');

    expect($network->isNetwork())->toBeTrue()
        ->and($network->isAlreadyCancelled())->toBeFalse()
        ->and($network->isNotCancellable())->toBeFalse();
});
