<?php

use App\Http\Middleware\AuthenticateCentralToken;
use App\Http\Middleware\EnsureCentralApiEnabled;
use App\Http\Middleware\EnsureCentralCustomersEnabled;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Support\CurrentGuestTheme;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Inertia\Inertia;
use Sentry\Laravel\Integration;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->preventRequestForgery(except: [
            'webhook/stripe/*',
            'webhook/revolut/*',
            'webhook/square/*',
            'webhook/viva/*',
            'webhook/mpgs/*',
            'webhook/authorizenet/*',
            'webhook/whop/*',
            'webhook/kurv/*',
            'webhook/nmi/*',
            'webhook/worldpay/*',
            'webhook/dodo/*',
            'webhook/paddle/*',
            'pay/*/square',
            'pay/*/clover/charge',
            'pay/*/mpgs/3ds-return',
        ]);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'central.enabled' => EnsureCentralApiEnabled::class,
            'central.token' => AuthenticateCentralToken::class,
            'central.customers' => EnsureCentralCustomersEnabled::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($e instanceof TokenMismatchException) {
                return back()->with(['message' => 'The page expired, please try again.']);
            }

            if ($request->is('api/*')) {
                return $response;
            }

            if (in_array($response->getStatusCode(), [403, 404, 500, 503], true)
                && ! app()->environment(['local', 'testing'])) {
                // An unknown address never runs HandleInertiaRequests, so the theme is passed here (spec 0023).
                return Inertia::render('Error', [
                    'status' => $response->getStatusCode(),
                    'guestTheme' => CurrentGuestTheme::get()->value,
                ])
                    ->toResponse($request)
                    ->setStatusCode($response->getStatusCode());
            }

            return $response;
        });
    })->create();
