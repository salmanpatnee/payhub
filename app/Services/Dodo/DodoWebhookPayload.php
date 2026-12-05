<?php

namespace App\Services\Dodo;

use Carbon\CarbonImmutable;

/**
 * Reads a decoded Dodo webhook body. With DodoClient this is the only place that knows Dodo
 * field names (spec 0017, AC-15). Names follow Dodo's docs (`type`, `timestamp`, `data.payment_id`,
 * `data.total_amount`, `data.currency`, `data.metadata`, `data.checkout_session_id`), confirmed against a real
 * `payment.succeeded` on staging on 2026-12-05 (`data.created_at` is when the payment was made, `timestamp` is the event time);
 * a field that is missing returns null, so the job fails closed and never completes a payment.
 */
class DodoWebhookPayload
{
    /** @param array<string, mixed> $body */
    public function __construct(private readonly array $body) {}

    public static function fromRawBody(string $raw): ?self
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? new self($decoded) : null;
    }

    public function eventType(): ?string
    {
        $type = $this->body['type'] ?? $this->body['event'] ?? null;

        return is_string($type) && $type !== '' ? $type : null;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $data = $this->body['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    public function dodoPaymentId(): ?string
    {
        return $this->string($this->data()['payment_id'] ?? null);
    }

    /** The PayHub payment UUID that DodoClient put in `metadata.payhub_payment_uuid`. */
    public function paymentUuid(): ?string
    {
        $metadata = $this->data()['metadata'] ?? null;

        return is_array($metadata) ? $this->string($metadata['payhub_payment_uuid'] ?? null) : null;
    }

    /** The checkout session id, used to find the payment when the metadata is missing. */
    public function sessionId(): ?string
    {
        return $this->string($this->data()['checkout_session_id'] ?? $this->data()['session_id'] ?? null);
    }

    /** Integer minor units, or null when absent or not a whole number. */
    public function totalAmount(): ?int
    {
        $value = $this->data()['total_amount'] ?? null;

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    public function currency(): ?string
    {
        $currency = $this->string($this->data()['currency'] ?? null);

        return $currency !== null ? strtolower($currency) : null;
    }

    public function paidAt(): ?CarbonImmutable
    {
        // created_at is when Dodo made the payment, not when it was paid; prefer a paid time, then the event time.
        $data = $this->data();
        $value = $data['paid_at'] ?? $data['completed_at'] ?? $this->body['timestamp'] ?? $data['created_at'] ?? null;

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        try {
            return is_int($value) ? CarbonImmutable::createFromTimestamp($value) : CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
