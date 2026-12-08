<?php

use App\Models\Payment;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\get;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

it('gives a new payment a short code from the allowed alphabet', function () {
    $payment = Payment::factory()->create();

    expect($payment->short_code)->toHaveLength(Payment::SHORT_CODE_LENGTH)
        ->and($payment->short_code)->toMatch('/^['.Payment::SHORT_CODE_ALPHABET.']+$/');
});

it('gives every payment a different short code', function () {
    $codes = Payment::factory()->count(5)->create()->pluck('short_code');

    expect($codes->unique())->toHaveCount(5);
});

it('opens the same pay page from the short link as from the uuid link', function () {
    $payment = Payment::factory()->dodo()->create();

    $viaUuid = get("/pay/{$payment->uuid}")->assertOk();
    $component = $viaUuid->viewData('page')['component'];

    get("/p/{$payment->short_code}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
});

it('opens the short link with a reference and ignores the reference text', function () {
    $payment = Payment::factory()->dodo()->create();

    get("/p/{$payment->short_code}/{$payment->urlReference()}")->assertOk();
    get("/p/{$payment->short_code}/WRONG-000001")->assertOk();
});

it('returns 404 for an unknown short code', function () {
    get('/p/zzzzzzzzzz')->assertNotFound();
    get('/p/zzzzzzzzzz/DODO-001049')->assertNotFound();
});

it('still opens the old uuid links, also for a payment without a short code', function () {
    $payment = Payment::factory()->dodo()->create();
    Payment::whereKey($payment->id)->update(['short_code' => null]);
    $payment->refresh();

    get("/pay/{$payment->uuid}")->assertOk();
    get("/pay/{$payment->uuid}/{$payment->urlReference()}")->assertOk();
});

it('sends the same security headers on the short link as on the uuid link', function () {
    $payment = Payment::factory()->dodo()->create();

    $uuidCsp = get("/pay/{$payment->uuid}")->headers->get('Content-Security-Policy');
    $shortCsp = get("/p/{$payment->short_code}")->headers->get('Content-Security-Policy');

    expect($shortCsp)->not->toBeNull()
        ->and(preg_replace("/nonce-[^']+/", 'nonce-x', $shortCsp))->toBe(preg_replace("/nonce-[^']+/", 'nonce-x', $uuidCsp));
});
