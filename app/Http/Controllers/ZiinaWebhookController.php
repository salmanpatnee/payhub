<?php

namespace App\Http\Controllers;

use App\Jobs\ResolveZiinaIntent;
use App\Models\ZiinaAccount;
use App\Models\ZiinaIntent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Ziina's webhook (spec 0024, AC-7). A valid signature only triggers a lookup, run after the response is sent.
 * The body is never trusted for a status.
 */
class ZiinaWebhookController extends Controller
{
    public function handle(Request $request, string $ziinaAccount): Response
    {
        $account = ctype_digit($ziinaAccount) ? ZiinaAccount::find((int) $ziinaAccount) : null;
        $secret = (string) $account?->webhook_secret;
        $signature = (string) $request->header('X-Hmac-Signature');

        if ($secret === '' || $signature === ''
            || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), strtolower($signature))) {
            Log::warning('Ziina webhook refused', ['ziina_account' => $ziinaAccount]);

            return response('unauthorized', 401);
        }

        $intentId = $request->input('data.id');
        $intent = is_string($intentId)
            ? ZiinaIntent::where('ziina_account_id', $account->id)->where('intent_id', $intentId)->first()
            : null;

        if ($intent === null) {
            Log::info('Ziina webhook for an unknown link', ['ziina_account_id' => $account->id]);

            return response('ok', 200);
        }

        ResolveZiinaIntent::dispatch($intent->id)->afterResponse();

        return response('ok', 200);
    }
}
