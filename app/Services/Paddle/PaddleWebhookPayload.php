<?php

namespace App\Services\Paddle;

use Carbon\CarbonImmutable;

/**
 * Reads a decoded Paddle webhook body. With PaddleClient this is the only place that knows Paddle
 * field names (spec 0019, AC-16). Names follow Paddle's docs (`event_id`, `event_type`, `occurred_at`,
 * `data.id`, `data.currency_code`, `data.details.totals.total`, `data.custom_data`) and are confirmed at the
 * staging check; a missing field returns null, so the job fails closed and never completes a payment.
 */
class PaddleWebhookPayload
{
    /** @param array<string, mixed> $body */
    public function __construct(private readonly array $body) {}

    public static function fromRawBody(string $raw): ?self
    {
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? new self($decoded) : null;
    }

    public function eventId(): ?string
    {
        return $this->string($this->body['event_id'] ?? null);
    }

    public function eventType(): ?string
    {
        return $this->string($this->body['event_type'] ?? null);
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $data = $this->body['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    /** Adjustment events (refunds and credits) carry their own id; the transaction is in `data.transaction_id`. */
    public function isAdjustment(): bool
    {
        return str_starts_with((string) $this->eventType(), 'adjustment.');
    }

    /** Paddle's transaction id (`txn_...`): `data.id` for transaction events, `data.transaction_id` for adjustments. */
    public function transactionId(): ?string
    {
        return $this->string($this->isAdjustment() ? ($this->data()['transaction_id'] ?? null) : ($this->data()['id'] ?? null));
    }

    /** The last payment attempt's error code on a failed transaction, display only. */
    public function lastPaymentErrorCode(): ?string
    {
        $payments = $this->data()['payments'] ?? null;

        if (! is_array($payments) || $payments === []) {
            return null;
        }

        $last = end($payments);

        return is_array($last) ? $this->string($last['error_code'] ?? null) : null;
    }

    /** The PayHub payment UUID that PaddleClient put in `custom_data.payhub_payment_uuid`. */
    public function paymentUuid(): ?string
    {
        $custom = $this->data()['custom_data'] ?? null;

        return is_array($custom) ? $this->string($custom['payhub_payment_uuid'] ?? null) : null;
    }

    /** Integer minor units, or null when absent or not a whole number. Paddle sends totals as strings. */
    public function total(): ?int
    {
        $totals = $this->data()['details']['totals'] ?? null;
        $value = is_array($totals) ? ($totals['total'] ?? null) : null;

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    public function currency(): ?string
    {
        $currency = $this->string($this->data()['currency_code'] ?? null);

        return $currency !== null ? strtolower($currency) : null;
    }

    public function occurredAt(): ?CarbonImmutable
    {
        $value = $this->body['occurred_at'] ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
