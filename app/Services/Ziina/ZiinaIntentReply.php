<?php

namespace App\Services\Ziina;

/** What Ziina says about one payment intent. With ZiinaClient, the only code that knows Ziina's field names. */
final readonly class ZiinaIntentReply
{
    public function __construct(
        public string $id,
        public string $status,
        public ?int $amount,
        public ?string $currency,
        public ?string $redirectUrl,
        public ?string $accountRef,
        public ?string $errorCode,
        public ?string $errorMessage,
    ) {}

    /** Null when the reply has no id or status PayHub can read. */
    public static function fromBody(mixed $body): ?self
    {
        if (! is_array($body) || ! is_string($body['id'] ?? null) || ! is_string($body['status'] ?? null) || $body['id'] === '') {
            return null;
        }

        $error = is_array($body['latest_error'] ?? null) ? $body['latest_error'] : [];

        return new self(
            id: $body['id'],
            status: $body['status'],
            amount: is_int($body['amount'] ?? null) ? $body['amount'] : null,
            currency: is_string($body['currency_code'] ?? null) ? strtolower($body['currency_code']) : null,
            redirectUrl: is_string($body['redirect_url'] ?? null) ? $body['redirect_url'] : null,
            accountRef: is_string($body['account_id'] ?? null) ? $body['account_id'] : null,
            errorCode: is_scalar($error['code'] ?? null) ? (string) $error['code'] : null,
            errorMessage: is_string($error['message'] ?? null) ? $error['message'] : null,
        );
    }

    /** The fields the attempt log may store, and nothing else. */
    public function loggable(): array
    {
        return array_filter([
            'id' => $this->id,
            'status' => $this->status,
            'amount' => $this->amount,
            'currency_code' => $this->currency,
            'error_code' => $this->errorCode,
            'error_message' => $this->errorMessage,
        ], fn ($value) => $value !== null);
    }
}
