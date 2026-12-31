<?php

use App\Jobs\ResolveCloverChargeAttempt;
use App\Models\CloverChargeAttempt;
use App\Services\Authorizenet\AuthorizenetStalePaymentSweep;
use App\Services\CentralBrands\SyncBrandsFromCentral;
use App\Services\Kurv\KurvStalePaymentSweep;
use App\Services\Ziina\ZiinaStalePaymentSweep;
use App\Services\Mpgs\MpgsStaleAttemptSweep;
use App\Services\Nmi\NmiStalePaymentSweep;
use App\Services\Square\SquareStalePaymentSweep;
use App\Services\Worldpay\WorldpayStalePaymentSweep;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Backstop for a Clover charge attempt orphaned by a dead queue worker — the
// immediate dispatch from chargeClover() covers the normal case; this sweep
// only re-dispatches ones that have gone stale (spec 0002, Build plan step 9).
Schedule::call(function () {
    CloverChargeAttempt::query()
        ->where('status', 'pending')
        ->where(function ($query) {
            $query->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<', now()->subMinutes(10));
        })
        ->each(fn (CloverChargeAttempt $attempt) => ResolveCloverChargeAttempt::dispatch($attempt->id));
})->name('clover:resolve-stale-charge-attempts')->everyTenMinutes()->withoutOverlapping();

// Backstop for MPGS attempts (spec 0005, AC-10): re-dispatches stale pending
// attempts to the read only resolver and expires prepared ones past the session
// lifetime. Never calls the gateway itself.
Schedule::call(new MpgsStaleAttemptSweep)
    ->name('mpgs:sweep-stale-attempts')->everyTenMinutes()->withoutOverlapping();

// Backstop for Authorize.net payments (spec 0006, AC-11): re-reads pending payments from
// the last 24 hours by invoice number, one list pass per account. Read only.
Schedule::call(new AuthorizenetStalePaymentSweep)
    ->name('authorizenet:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Backstop for NMI payments (spec 0012, AC-15): looks again at pending payments charged in the last 48 hours.
// Read only, never creates a charge, works with the sync queue.
Schedule::call(new NmiStalePaymentSweep)
    ->name('nmi:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Backstop for Kurv payments (spec 0010, AC-10): looks again at pending payments whose link is 2 minutes
// to 72 hours old. Read only, never creates a Kurv request, works with the sync queue.
Schedule::call(new KurvStalePaymentSweep)
    ->name('kurv:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Backstop for Ziina payments (spec 0024, AC-8): asks Ziina about every open link. Read only, sync queue safe.
Schedule::call(new ZiinaStalePaymentSweep)
    ->name('ziina:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Backstop for Square payments: a synchronous CreatePayment call that failed with a network
// error, timeout or 5xx (not a clean decline) leaves no trace to correlate payment.updated
// against. Looks again at pending payments whose charge call started 2 minutes to 72 hours
// ago. Read only, never creates a charge, works with the sync queue.
Schedule::call(new SquareStalePaymentSweep)
    ->name('square:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Ask Stripe whether each account can still take payments (spec 0004).
// Schedule::call, not Schedule::command: a command spawns a subprocess via Symfony Process,
// which needs proc_open — disabled on some shared hosts (Sentry PAYHUB-BACKEND-47).
Schedule::call(fn () => Artisan::call('stripe:check-health'))
    ->name('stripe:check-health')->everyFifteenMinutes()->withoutOverlapping();

// Backstop for Worldpay payments (spec 0014, AC-11): looks again at payments whose newest hosted page is 2 minutes
// to 72 hours old. Read only, never creates a page, works with the sync queue.
Schedule::call(new WorldpayStalePaymentSweep)
    ->name('worldpay:sweep-stale-payments')->everyTenMinutes()->withoutOverlapping();

// Paddle (spec 0019, AC-8): cancel the Paddle transaction of an expired pending payment so it cannot be paid.
// Schedule::call, not Schedule::command: see the proc_open note on stripe:check-health above.
Schedule::call(fn () => Artisan::call('paddle:cancel-expired-transactions'))
    ->name('paddle:cancel-expired-transactions')->everyTenMinutes()->withoutOverlapping();

// Sales portal (spec 0020, AC-8): send completed payments to the portal, with retries. Needs the host cron
// to run schedule:run every minute. Sends nothing until PORTAL_WEBHOOK_* are set.
// Schedule::call, not Schedule::command: see the proc_open note on stripe:check-health above.
Schedule::call(fn () => Artisan::call('portal:deliver-completed'))
    ->name('portal:deliver-completed')->everyMinute()->withoutOverlapping(10);

// Brands from PayHub Central (spec 0022, AC-2): copies the brand list into the local table. Central's ping does it at once; this hourly run is the safety net. Does nothing
// until CENTRAL_BRANDS_URL and CENTRAL_BRANDS_TOKEN are both set. Never throws, so it cannot stop the scheduler.
Schedule::call(function () {
    $sync = app(SyncBrandsFromCentral::class);

    if ($sync->isConfigured()) {
        $sync->run();
    }
})->name('central:sync-brands')->hourly()->withoutOverlapping();
