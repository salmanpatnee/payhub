<?php

namespace App\Providers;

use App\Models\BankAccount;
use App\Models\Payment;
use App\Models\ZelleAccount;
use App\Policies\BankAccountPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\ZelleAccountPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(BankAccount::class, BankAccountPolicy::class);
        Gate::policy(ZelleAccount::class, ZelleAccountPolicy::class);

        // Payment-UUID keyed, not the default IP keyed throttle — the pay page is
        // public and unauthenticated, so IP alone would let one client exhaust every
        // other client's attempts (or a client behind a shared/proxy IP exhaust their
        // own too early). See spec 0002 (Clover Hosted Iframe), AC-11.
        //
        // route('payment') is the raw route-parameter STRING here, not a bound
        // Payment model — throttle middleware runs before SubstituteBindings
        // resolves it (confirmed live, 2026-09-18: it was always falling through
        // to the IP fallback, so this throttle was silently IP-keyed for every
        // client the whole time). Payment's getRouteKeyName() is 'uuid', so the
        // raw string already *is* the uuid — no ->uuid access needed or possible.
        // Short pay link (/p/{code}): per IP, so guessing codes gets throttled. Codes carry
        // about 49 bits of randomness, this is only a second line of defence.
        RateLimiter::for('pay-page', fn (Request $request): Limit => Limit::perMinute(60)->by(
            $request->ip()
        ));

        // Success page screenshot upload: per payment (uuid), plus the page retries while the
        // webhook is still pending, so the ceiling leaves room for that.
        RateLimiter::for('proof-upload', fn (Request $request): Limit => Limit::perMinute(20)->by(
            $request->route('payment') ?? $request->ip()
        ));

        RateLimiter::for('clover-charge',fn (Request $request): Limit => Limit::perHour(10)->by(
            $request->route('payment') ?? $request->ip()
        ));

        // MPGS (spec 0005, AC-12): same payment-UUID key as clover-charge. Session
        // prepare fires on every pay page load (the hosted fields need a session
        // first), so it gets the higher ceiling. Both are starting defaults.
        RateLimiter::for('mpgs-session', fn (Request $request): Limit => Limit::perHour(20)->by(
            $request->route('payment') ?? $request->ip()
        ));
        RateLimiter::for('mpgs-pay', fn (Request $request): Limit => Limit::perHour(10)->by(
            $request->route('payment') ?? $request->ip()
        ));

        // Authorize.net (spec 0007, AC-11): card testing guard. 15 charge requests per payment
        // and 20 per IP per hour (starting defaults); the first limit hit answers 429 with no gateway call.
        // The per payment limit sits above the card attempt lock (3 failed cards), so an admin release
        // still gives the payer a full set of tries.
        // Whop (spec 0009, AC-6): 10 checkout calls per payment and 30 per IP per hour. Reuse calls count.
        RateLimiter::for('whop-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('whop-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(30)->by('whop-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Dodo (spec 0017, AC-7): 10 checkout calls per payment and `ip_cap_per_hour` per IP per hour. Reuse calls count.
        RateLimiter::for('dodo-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('dodo-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour((int) config('services.dodo.ip_cap_per_hour', 30))->by('dodo-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Dodo embed page diagnostics (spec 0018, AC-9): 20 per payment and 60 per IP per hour, then a quiet 429.
        RateLimiter::for('dodo-event', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(20)->by('dodo-event-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(60)->by('dodo-event-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Paddle (spec 0019, AC-7): 10 checkout calls per payment and `ip_cap_per_hour` per IP per hour. Reuse calls count.
        RateLimiter::for('paddle-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('paddle-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour((int) config('services.paddle.ip_cap_per_hour', 30))->by('paddle-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Paddle pay page diagnostics (spec 0019, AC-15): 20 per payment and 60 per IP per hour, then a quiet 429.
        RateLimiter::for('paddle-event', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(20)->by('paddle-event-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(60)->by('paddle-event-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Kurv (spec 0010, AC-6): 10 checkout calls per payment and 30 per IP per hour. Reuse calls count.
        RateLimiter::for('kurv-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('kurv-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(30)->by('kurv-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // Ziina (spec 0024): same limits as Kurv for Pay now, and the status poll runs every 3 seconds.
        RateLimiter::for('ziina-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('ziina-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(30)->by('ziina-ip:'.$request->ip())->response($tooMany),
            ];
        });
        RateLimiter::for('ziina-status', fn (Request $request) => Limit::perMinute(60)->by('ziina-status:'.$request->ip()));

        // Worldpay (spec 0014, AC-7): 10 checkout calls per payment and 30 per IP per hour. Reuse calls count.
        RateLimiter::for('worldpay-checkout', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(10)->by('worldpay-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(30)->by('worldpay-ip:'.$request->ip())->response($tooMany),
            ];
        });

        // NMI (spec 0012, AC-13): real sale requests only, 5 per payment and 20 per IP per hour. A 3DS failure
        // report is limited by its own limiter and never counts here.
        RateLimiter::for('nmi-charge', function (Request $request): array {
            if ($request->boolean('three_ds_failed')) {
                return [Limit::none()];
            }

            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(5)->by('nmi-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(20)->by('nmi-ip:'.$request->ip())->response($tooMany),
            ];
        });

        RateLimiter::for('nmi-3ds-report', function (Request $request): array {
            if (! $request->boolean('three_ds_failed')) {
                return [Limit::none()];
            }

            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [Limit::perHour(20)->by('nmi-3ds-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany)];
        });

        // Page diagnostics from the NMI pay page: a few per payment per hour is plenty.
        RateLimiter::for('nmi-page-event', function (Request $request): array {
            return [Limit::perHour(20)->by('nmi-event-payment:'.($request->route('payment') ?? $request->ip()))
                ->response(fn () => response()->noContent())];
        });

        RateLimiter::for('authorizenet-charge', function (Request $request): array {
            $tooMany = fn () => response()->json(['message' => 'Too many attempts. Please try again later.'], 429);

            return [
                Limit::perHour(15)->by('authorizenet-payment:'.($request->route('payment') ?? $request->ip()))->response($tooMany),
                Limit::perHour(20)->by('authorizenet-ip:'.$request->ip())->response($tooMany),
            ];
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(6));

        // Central dashboard summary (spec 0008, AC-4): IP limit runs before the token check,
        // so token guessing is slowed; the 6 per minute token limit lives in AuthenticateCentralToken
        RateLimiter::for('central-ip', fn (Request $request): Limit => Limit::perMinute(30)->by('central-ip:'.$request->ip()));
    }
}
