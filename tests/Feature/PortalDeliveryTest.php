<?php

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'portal.url' => 'https://portal.test/payhook/completed',
        'portal.secret' => 'test-secret',
        'portal.source' => 'prism',
        'portal.start' => '2026-01-01',
    ]);
});

function completedPayment(array $attributes = []): Payment
{
    return Payment::factory()->create(array_merge([
        'status' => 'completed',
        'paid_at' => now()->subMinutes(5),
        'amount' => 12000,
        'currency' => 'usd',
    ], $attributes));
}

function portalRow(Payment $payment): object
{
    return DB::table('payments')->where('id', $payment->id)->first();
}

// AC-8
it('delivers a completed payment with a valid signature and marks it delivered', function () {
    Http::fake(['portal.test/*' => Http::response(['result' => 'confirmed'], 200)]);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed')->assertSuccessful();

    Http::assertSent(function ($request) use ($payment) {
        $timestamp = $request->header('X-Payhook-Timestamp')[0];
        $body = $request->body();
        $data = json_decode($body, true);

        return $request->url() === 'https://portal.test/payhook/completed'
            && $request->header('X-Payhook-Source')[0] === 'prism'
            && $request->header('X-Payhook-Signature')[0] === hash_hmac('sha256', $timestamp.'.'.$body, 'test-secret')
            && $data['uuid'] === $payment->uuid
            && $data['event_id'] === 'payment.completed:'.$payment->uuid
            && $data['amount'] === 12000
            && $data['currency'] === 'USD'
            && $data['short_code'] === $payment->short_code
            && $data['reference'] === $payment->urlReference();
    });

    $row = portalRow($payment);
    expect($row->portal_notified_at)->not->toBeNull()
        ->and($row->portal_attempts)->toBe(1)
        ->and($row->portal_last_error)->toBeNull();
});

it('treats already_confirmed and a known 409 as answered', function (int $status, array $reply) {
    Http::fake(['portal.test/*' => Http::response($reply, $status)]);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed');

    expect(portalRow($payment)->portal_notified_at)->not->toBeNull();
})->with([
    'already confirmed' => [200, ['result' => 'already_confirmed']],
    'amount mismatch' => [409, ['result' => 'no_match', 'reason' => 'amount_mismatch']],
    'ambiguous' => [409, ['result' => 'no_match', 'reason' => 'ambiguous']],
    'rejected' => [409, ['result' => 'no_match', 'reason' => 'rejected']],
]);

it('keeps the refusal reason for the admin on a 409', function () {
    Http::fake(['portal.test/*' => Http::response(['result' => 'no_match', 'reason' => 'ambiguous'], 409)]);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed');

    expect(portalRow($payment)->portal_last_error)->toBe('portal refused: ambiguous');
});

it('does not send payments that are pending, failed, delivered, soft deleted or before the start date', function () {
    Http::fake(['portal.test/*' => Http::response(['result' => 'confirmed'], 200)]);
    Payment::factory()->create(['status' => 'pending']);
    Payment::factory()->create(['status' => 'failed']);
    completedPayment(['portal_attempts' => 1])->forceFill(['portal_notified_at' => now()])->save();
    completedPayment()->delete();
    completedPayment(['paid_at' => '2025-12-31 23:59:00']);

    $this->artisan('portal:deliver-completed');

    Http::assertNothingSent();
});

it('does not send a payment whose next attempt is still in the future', function () {
    Http::fake();
    $payment = completedPayment();
    DB::table('payments')->where('id', $payment->id)->update(['portal_next_attempt_at' => now()->addMinutes(5)]);

    $this->artisan('portal:deliver-completed');

    Http::assertNothingSent();
});

// AC-9
it('retries on anything that is not a known JSON answer', function (string $name, $fake) {
    Http::fake(['portal.test/*' => $fake]);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed');

    $row = portalRow($payment);
    expect($row->portal_notified_at)->toBeNull()
        ->and($row->portal_attempts)->toBe(1)
        ->and($row->portal_next_attempt_at)->not->toBeNull()
        ->and($row->portal_last_error)->not->toBeEmpty();
})->with([
    '404' => ['404', fn () => Http::response(['result' => 'no_match', 'reason' => 'not_found'], 404)],
    '500' => ['500', fn () => Http::response('boom', 500)],
    'html page' => ['html', fn () => Http::response('<html>ok</html>', 200)],
    '200 unknown result' => ['unknown', fn () => Http::response(['result' => 'weird'], 200)],
    '409 unknown reason' => ['409', fn () => Http::response(['result' => 'no_match', 'reason' => 'other'], 409)],
    'redirect' => ['redirect', fn () => Http::response('', 302, ['Location' => 'https://elsewhere.test'])],
    'timeout' => ['timeout', fn () => function () {
        throw new ConnectionException('timed out');
    }],
]);

it('doubles the delay from 1 minute up to 60 minutes', function () {
    Http::fake(['portal.test/*' => Http::response('boom', 500)]);
    $payment = completedPayment();
    $delays = [];

    foreach (range(1, 9) as $i) {
        $this->artisan('portal:deliver-completed');
        $next = portalRow($payment)->portal_next_attempt_at;
        $delays[] = (int) round(now()->diffInMinutes($next, false));
        DB::table('payments')->where('id', $payment->id)->update(['portal_next_attempt_at' => now()->subSecond()]);
    }

    expect($delays)->toBe([1, 2, 4, 8, 16, 32, 60, 60, 60]);
});

it('gives up 48 hours after paid_at and keeps the last error', function () {
    Http::fake(['portal.test/*' => Http::response('boom', 500)]);
    $payment = completedPayment(['paid_at' => now()->subHours(47)]);

    $this->artisan('portal:deliver-completed');
    expect(portalRow($payment)->portal_notified_at)->toBeNull();

    DB::table('payments')->where('id', $payment->id)->update(['paid_at' => now()->subHours(49), 'portal_next_attempt_at' => null]);
    Http::fake();

    $this->artisan('portal:deliver-completed');

    $row = portalRow($payment);
    expect($row->portal_notified_at)->not->toBeNull()
        ->and($row->portal_last_error)->toBe('portal answered 500 without a known result');
    Http::assertNothingSent();
});

it('logs a warning for a 401 once per payment', function () {
    Http::fake(['portal.test/*' => Http::response(['result' => 'error', 'reason' => 'unauthorized'], 401)]);
    Log::spy();
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed');
    DB::table('payments')->where('id', $payment->id)->update(['portal_next_attempt_at' => null]);
    $this->artisan('portal:deliver-completed');

    Log::shouldHaveReceived('warning')->once();
    expect(portalRow($payment)->portal_attempts)->toBe(2);
});

it('keeps updated_at unchanged when it records a delivery', function () {
    Http::fake(['portal.test/*' => Http::response(['result' => 'confirmed'], 200)]);
    $payment = completedPayment(['paid_at' => null]);
    DB::table('payments')->where('id', $payment->id)->update(['updated_at' => now()->subMinutes(10)]);
    $before = portalRow($payment)->updated_at;

    $this->artisan('portal:deliver-completed');

    expect(portalRow($payment)->updated_at)->toBe($before)
        ->and(portalRow($payment)->portal_notified_at)->not->toBeNull();
});

// AC-10
it('sends nothing when the url, secret, source or start date is empty', function (string $key) {
    Http::fake();
    config(["portal.{$key}" => '']);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed')->assertSuccessful();

    Http::assertNothingSent();
    expect(portalRow($payment)->portal_attempts)->toBe(0);
})->with(['url', 'secret', 'source', 'start']);

it('refuses a url that is not https', function () {
    Http::fake();
    config(['portal.url' => 'http://portal.test/payhook/completed']);
    $payment = completedPayment();

    $this->artisan('portal:deliver-completed')->assertSuccessful();

    Http::assertNothingSent();
    expect(portalRow($payment)->portal_notified_at)->toBeNull();
});
