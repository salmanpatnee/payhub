<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCentralToken
{
    /**
     * @param  int  $limit  calls a minute per token
     * @param  string  $counter  name of the rate limit counter, so each endpoint family counts on its own
     */
    public function handle(Request $request, Closure $next, int $limit = 6, string $counter = 'summary'): Response
    {
        $startedAt = hrtime(true);
        $token = (string) $request->bearerToken();
        $slot = $token === '' ? null : $this->matchingSlot(hash('sha256', $token));

        if ($slot === null) {
            $this->audit($request, 'unauthenticated', null, $startedAt);

            return response()->json(['error' => 'unauthenticated'], 401);
        }

        // Keyed on a hash of the token, never the token itself. Done here, not as a
        // throttle middleware, because Laravel sorts throttle ahead of this middleware.
        // The summary keeps its original key, so its counter is unchanged by the other endpoints.
        $limiterKey = 'central-token:'.hash('sha256', 'central-limit|'.($counter === 'summary' ? '' : $counter.'|').$token);

        if (RateLimiter::tooManyAttempts($limiterKey, $limit)) {
            return response()->json(['message' => 'Too Many Attempts.'], 429, [
                'Retry-After' => RateLimiter::availableIn($limiterKey),
            ]);
        }

        RateLimiter::hit($limiterKey, 60);

        $response = $next($request);

        $this->audit($request, 'ok', $slot, $startedAt, $response->getStatusCode());

        return $response;
    }

    private function matchingSlot(string $hash): ?string
    {
        $matched = null;

        foreach (['current' => 'token_hash_current', 'next' => 'token_hash_next'] as $slot => $key) {
            $stored = strtolower((string) config("central.{$key}"));

            if ($stored !== '' && hash_equals($stored, $hash) && $matched === null) {
                $matched = $slot;
            }
        }

        return $matched;
    }

    private function audit(Request $request, string $result, ?string $slot, int $startedAt, ?int $status = null): void
    {
        $context = [
            'endpoint' => $request->route()?->getName() ?? 'unknown',
            'result' => $result,
            'slot' => $slot,
            'ip' => $request->ip(),
            'duration_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
        ];

        if ($status !== null) {
            $context['status'] = $status;
        }

        // Summary and customer list range: plain dates, nothing personal.
        if (in_array($context['endpoint'], ['central.summary', 'central.customers.list'], true)) {
            foreach (['from', 'to'] as $key) {
                $value = $request->query($key);
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $context[$key] = $value;
                }
            }
        }

        // History only: a keyed hash of the email, never the email, search text or token.
        $email = $request->query('email');
        if ($context['endpoint'] === 'central.customers.history' && is_string($email) && trim($email) !== '') {
            $context['email_hash'] = substr(hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key')), 0, 16);
        }

        Log::channel('central_audit')->info('central api call', $context);
    }
}
