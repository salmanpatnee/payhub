<?php

namespace App\Services\Ziina;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/**
 * Thin wrapper over the Ziina API for one account (spec 0024). Build one per account:
 * app()->make(ZiinaClient::class, ['apiKey' => $account->api_key]). Never a global key.
 *
 * The key can move money out, so this class deliberately has no transfer or refund method.
 */
class ZiinaClient
{
    public function __construct(private readonly string $apiKey) {}

    /** Throws RequestException, ConnectionException, or UnexpectedValueException on an unreadable reply. */
    public function createIntent(
        int $amount,
        string $currency,
        bool $test,
        int $expiryMs,
        string $message,
        string $successUrl,
        string $cancelUrl,
        string $failureUrl,
    ): ZiinaIntentReply {
        $response = $this->request()->post('/payment_intent', [
            'amount' => $amount,
            'currency_code' => strtoupper($currency),
            'test' => $test,
            // Ziina documents this as a string of Unix milliseconds.
            'expiry' => (string) $expiryMs,
            'allow_tips' => false,
            'message' => $message,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'failure_url' => $failureUrl,
        ])->throw();

        $reply = ZiinaIntentReply::fromBody($response->json());

        if ($reply === null || $reply->redirectUrl === null || ! str_starts_with($reply->redirectUrl, 'https://')) {
            throw new UnexpectedValueException('Ziina sent a create reply PayHub could not read.');
        }

        return $reply;
    }

    public function getIntent(string $intentId): ZiinaIntentReply
    {
        $response = $this->request()->get('/payment_intent/'.rawurlencode($intentId))->throw();
        $reply = ZiinaIntentReply::fromBody($response->json());

        if ($reply === null || $reply->id !== $intentId) {
            throw new UnexpectedValueException('Ziina sent a lookup reply PayHub could not read.');
        }

        return $reply;
    }

    /**
     * Read only key check: looks up a payment that cannot exist. 200 when Ziina accepted the key and found
     * nothing, else Ziina's HTTP status. `GET /account` is not used: it takes OAuth tokens only, not API keys.
     * Throws ConnectionException.
     */
    public function ping(): int
    {
        $response = $this->request()->get('/payment_intent/00000000-0000-0000-0000-000000000000');

        return $response->json('code') === 'PAYMENT_INTENT_NOT_FOUND' ? 200 : $response->status();
    }

    /** Replaces the account's only webhook address. True when Ziina accepted it. */
    public function registerWebhook(string $url, string $secret): bool
    {
        return $this->request()
            ->post('/webhook', ['url' => $url, 'secret' => $secret])
            ->throw()
            ->json('success') === true;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.ziina.host'), '/'))
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.ziina.timeout', 15));
    }
}
