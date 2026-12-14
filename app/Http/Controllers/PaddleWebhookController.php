<?php

namespace App\Http\Controllers;

use App\Jobs\HandlePaddleWebhookJob;
use App\Models\PaddleAccount;
use App\Services\Paddle\PaddleWebhookPayload;
use App\Services\Paddle\PaddleWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaddleWebhookController extends Controller
{
    /**
     * Spec 0019, AC-11. An inactive account is still processed (a payment may be mid flight).
     * Missing account row: 404 from route model binding. 401 until a webhook secret is saved.
     */
    public function handle(Request $request, PaddleAccount $paddleAccount): Response
    {
        if ($paddleAccount->webhook_secret === null || $paddleAccount->webhook_secret === '') {
            return response('Webhook secret not set', 401);
        }

        $rawBody = $request->getContent();

        if (! PaddleWebhookSignature::isValid($rawBody, (string) $request->header('Paddle-Signature', ''), $paddleAccount->webhook_secret)) {
            return response('Invalid signature', 401);
        }

        $eventId = PaddleWebhookPayload::fromRawBody($rawBody)?->eventId();

        // A signed body with no event id cannot be deduplicated: nothing to do, and a retry would not help.
        if ($eventId === null) {
            Log::error('Paddle webhook has no event id', ['paddle_account_id' => $paddleAccount->id]);

            return response('', 200);
        }

        try {
            // Runs inside the request (well under Paddle's 5 second limit). 200 only when it finishes.
            HandlePaddleWebhookJob::dispatchSync($paddleAccount->id, $eventId, $rawBody);
        } catch (Throwable $e) {
            Log::error('Paddle webhook job failed', [
                'paddle_account_id' => $paddleAccount->id,
                'event_id' => $eventId,
                'error' => $e->getMessage(),
            ]);
            report($e);

            return response('', 500);
        }

        return response('', 200);
    }
}
