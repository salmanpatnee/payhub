<?php

namespace App\Services\Dodo;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper over the Dodo Payments REST API for one account (spec 0017).
 *
 * Build one per DodoAccount with that account's decrypted key, never a global credential:
 * app()->make(DodoClient::class, ['apiKey' => ..., 'environment' => ...]). Laravel's Http client is
 * used (build plan step 0 fallback: no PHP SDK is documented). This class and DodoWebhookPayload
 * are the only places that know Dodo field names.
 */
class DodoClient
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $environment = 'test_mode',
    ) {}

    /**
     * Create the one checkout session for a payment (AC-6). Throws RequestException on 4xx/5xx and
     * ConnectionException on timeout. `amount` carries the Pay What You Want price in minor units.
     *
     * @param  array<string, string>  $metadata
     * @return array{id: string, url: string, expires_at: ?CarbonImmutable}
     */
    public function createCheckoutSession(
        string $productId,
        int $amountCents,
        string $currency,
        string $email,
        ?string $name,
        ?string $country,
        string $returnUrl,
        array $metadata,
        bool $embed = false,
    ): array {
        $body = [
            'product_cart' => [['product_id' => $productId, 'quantity' => 1, 'amount' => $amountCents]],
            'billing_currency' => strtoupper($currency),
            'customer' => array_filter(['email' => $email, 'name' => $name], fn ($v) => $v !== null && $v !== ''),
            'minimal_address' => true,
            'allowed_payment_method_types' => array_values((array) config($embed ? 'services.dodo.embed_payment_methods' : 'services.dodo.allowed_payment_methods', [])),
            'return_url' => $returnUrl,
            // Skip Dodo's own "Payment Successful" screen and go straight to return_url (redirect and embed).
            'feature_flags' => ['redirect_immediately' => true],
            'metadata' => $metadata,
        ];

        if (is_string($country) && preg_match('/^[A-Za-z]{2}$/', $country) === 1) {
            $body['billing_address'] = ['country' => strtoupper($country)];
        }

        $reply = $this->request()->post('/checkouts', $body)->throw()->json();

        $id = is_array($reply) ? ($reply['session_id'] ?? null) : null;
        $url = is_array($reply) ? ($reply['checkout_url'] ?? null) : null;

        if (! is_string($id) || $id === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new \UnexpectedValueException('Unreadable Dodo checkout session reply.');
        }

        $expires = $reply['expires_at'] ?? null;

        try {
            $expiresAt = is_string($expires) && $expires !== '' ? CarbonImmutable::parse($expires) : null;
        } catch (\Throwable) {
            $expiresAt = null;
        }

        return ['id' => $id, 'url' => $url, 'expires_at' => $expiresAt];
    }

    /**
     * Read only look at a session (AC-7). Returns the payment status Dodo reports for it:
     * null while the client is still entering details, else a string such as succeeded, failed or processing.
     * Throws on any HTTP or connection problem or an unreadable reply, so the caller fails closed.
     *
     * @return array{payment_id: ?string, payment_status: ?string}
     */
    public function sessionStatus(string $sessionId): array
    {
        $reply = $this->request()->get('/checkouts/'.rawurlencode($sessionId))->throw()->json();

        if (! is_array($reply) || ! array_key_exists('payment_status', $reply)) {
            throw new \UnexpectedValueException('Unreadable Dodo checkout status reply.');
        }

        $status = $reply['payment_status'];
        $paymentId = $reply['payment_id'] ?? null;

        if ($status !== null && ! is_string($status)) {
            throw new \UnexpectedValueException('Unreadable Dodo payment status.');
        }

        return [
            'payment_id' => is_string($paymentId) && $paymentId !== '' ? $paymentId : null,
            'payment_status' => $status,
        ];
    }

    /**
     * Facts about a product for Test connection (AC-2). Throws RequestException on 4xx/5xx.
     *
     * @return array{one_time: bool, pay_what_you_want: bool, tax_inclusive: bool, currency: ?string, minimum: ?int}
     */
    public function product(string $productId): array
    {
        $reply = $this->request()->get('/products/'.rawurlencode($productId))->throw()->json();

        $price = is_array($reply) && is_array($reply['price'] ?? null) ? $reply['price'] : [];
        $type = $price['type'] ?? null;
        $currency = $price['currency'] ?? null;
        $minimum = $price['price'] ?? null;

        return [
            'one_time' => $type === 'one_time_price' || ($type === null && ($reply['is_recurring'] ?? false) === false && $price !== []),
            'pay_what_you_want' => ($price['pay_what_you_want'] ?? false) === true,
            'tax_inclusive' => ($price['tax_inclusive'] ?? false) === true,
            'currency' => is_string($currency) ? strtolower($currency) : null,
            'minimum' => is_int($minimum) ? $minimum : null,
        ];
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config("services.dodo.hosts.{$this->hostKey()}"), '/'))
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) config('services.dodo.connect_timeout', 5))
            ->timeout((int) config('services.dodo.timeout', 15));
    }

    private function hostKey(): string
    {
        return $this->environment === 'live_mode' ? 'live_mode' : 'test_mode';
    }
}
