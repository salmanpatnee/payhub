<?php

namespace App\Http\Controllers;

use App\Jobs\HandleDodoWebhookJob;
use App\Models\DodoAccount;
use App\Services\Dodo\DodoWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class DodoWebhookController extends Controller
{
    /**
     * Spec 0017, AC-11. An inactive account is still processed (a payment may be mid flight).
     * Missing account row: 404 from route model binding.
     */
    public function handle(Request $request, DodoAccount $dodoAccount): Response
    {
        if ($dodoAccount->webhook_secret === null || $dodoAccount->webhook_secret === '') {
            return response('Webhook secret not set', 401);
        }

        $rawBody = $request->getContent();
        $webhookId = (string) $request->header('webhook-id', '');

        if (! DodoWebhookSignature::isValid(
            $rawBody,
            $webhookId,
            (string) $request->header('webhook-timestamp', ''),
            (string) $request->header('webhook-signature', ''),
            $dodoAccount->webhook_secret,
        )) {
            return response('Invalid signature', 401);
        }

        try {
            // Runs inside the request (well under Dodo's 30 second limit). 200 only when it finishes.
            HandleDodoWebhookJob::dispatchSync($dodoAccount->id, $webhookId, $rawBody);
        } catch (Throwable $e) {
            Log::error('Dodo webhook job failed', [
                'dodo_account_id' => $dodoAccount->id,
                'webhook_id' => $webhookId,
                'error' => $e->getMessage(),
            ]);
            report($e);

            return response('', 500);
        }

        return response('', 200);
    }
}
