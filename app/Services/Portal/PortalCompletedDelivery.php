<?php

namespace App\Services\Portal;

use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends a signed "payment completed" message to the sales portal (spec 0020).
 *
 * Reads completed payments from the database, so it needs no change in the 13 places that set Completed.
 * It never changes Payment.status. Only a JSON reply with a known result counts as an answer; everything
 * else is retried with a doubling delay until 48 hours after the payment was paid.
 */
class PortalCompletedDelivery
{
    private const CONFIRMED_RESULTS = ['confirmed', 'already_confirmed'];

    private const REFUSED_REASONS = ['amount_mismatch', 'ambiguous', 'rejected'];

    /**
     * @return array{delivered:int, retry:int, gave_up:int, skipped:string|null}
     */
    public function run(): array
    {
        $summary = ['delivered' => 0, 'retry' => 0, 'gave_up' => 0, 'skipped' => null];

        $start = $this->startsAt();

        if ($start === null) {
            $summary['skipped'] = 'not configured';

            return $summary;
        }

        if (! str_starts_with((string) config('portal.url'), 'https://')) {
            // Refused before any HTTP call: the body carries an amount.
            $summary['skipped'] = 'PORTAL_WEBHOOK_URL is not https';
            Log::warning('Portal delivery skipped: PORTAL_WEBHOOK_URL is not https');

            return $summary;
        }

        $payments = Payment::query()
            ->where('status', 'completed')
            ->whereNull('portal_notified_at')
            ->where(function ($query): void {
                $query->whereNull('portal_next_attempt_at')->orWhere('portal_next_attempt_at', '<=', now());
            })
            ->whereRaw('COALESCE(paid_at, updated_at) >= ?', [$start->format('Y-m-d H:i:s')])
            // A payment completed by a Ziina test link is never sent to the portal (spec 0024, AC-11).
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ziina_intents')
                ->whereColumn('ziina_intents.intent_id', 'payments.ziina_intent_id')
                ->where('ziina_intents.is_test', true))
            ->orderBy('id')
            ->limit((int) config('portal.batch', 50))
            ->get();

        foreach ($payments as $payment) {
            $summary[$this->deliver($payment)]++;
        }

        return $summary;
    }

    /**
     * @return 'delivered'|'retry'|'gave_up'
     */
    private function deliver(Payment $payment): string
    {
        $paidAt = $payment->paid_at ?? $payment->updated_at;

        if ($paidAt->copy()->addHours((int) config('portal.give_up_hours', 48))->isPast()) {
            $this->save($payment, ['portal_notified_at' => now(), 'portal_next_attempt_at' => null]);

            return 'gave_up';
        }

        [$answered, $detail, $status] = $this->send($payment);

        if ($answered) {
            $this->save($payment, [
                'portal_notified_at' => now(),
                'portal_next_attempt_at' => null,
                'portal_attempts' => $payment->portal_attempts + 1,
                // A refusal (409) is kept for the admin; a confirmation clears an older failure.
                'portal_last_error' => $detail,
            ]);

            return 'delivered';
        }

        if ($status === 401 && $payment->portal_last_error !== $detail) {
            // A wrong secret or source: say so once per payment, so it is noticed.
            Log::warning('Portal rejected the signature (401). Check PORTAL_WEBHOOK_SECRET and PORTAL_WEBHOOK_SOURCE.', [
                'payment_uuid' => $payment->uuid,
            ]);
        }

        $delay = min(2 ** $payment->portal_attempts, (int) config('portal.max_backoff_minutes', 60));

        $this->save($payment, [
            'portal_attempts' => $payment->portal_attempts + 1,
            'portal_next_attempt_at' => now()->addMinutes($delay),
            'portal_last_error' => Str::limit($detail, 255, ''),
        ]);

        return 'retry';
    }

    /**
     * @return array{0:bool, 1:string|null, 2:int|null} answered, detail text, http status
     */
    private function send(Payment $payment): array
    {
        $body = json_encode($this->message($payment), JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        $secret = (string) config('portal.secret');

        try {
            $response = Http::timeout((int) config('portal.timeout_seconds', 10))
                ->withoutRedirecting()
                ->withHeaders([
                    'X-Payhook-Source' => (string) config('portal.source'),
                    'X-Payhook-Timestamp' => $timestamp,
                    'X-Payhook-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $secret),
                ])
                ->withBody($body, 'application/json')
                ->post((string) config('portal.url'));
        } catch (\Throwable $e) {
            // Class name only: a connection message can carry the URL and local detail.
            return [false, 'request failed: '.class_basename($e), null];
        }

        $status = $response->status();
        $json = $response->json();
        $result = is_array($json) ? ($json['result'] ?? null) : null;
        $reason = is_array($json) ? ($json['reason'] ?? null) : null;

        if ($status === 200 && in_array($result, self::CONFIRMED_RESULTS, true)) {
            return [true, null, $status];
        }

        if ($status === 409 && $result === 'no_match' && in_array($reason, self::REFUSED_REASONS, true)) {
            return [true, 'portal refused: '.$reason, $status];
        }

        return [false, 'portal answered '.$status.($status === 401 ? '' : ' without a known result'), $status];
    }

    /**
     * @return array<string, mixed>
     */
    private function message(Payment $payment): array
    {
        return [
            'event_id' => 'payment.completed:'.$payment->uuid,
            'uuid' => $payment->uuid,
            'short_code' => $payment->short_code,
            // The same text the pay link ends with, so the portal can match /p/<short_code>/<reference>.
            'reference' => $payment->urlReference(),
            'reference_code' => $payment->reference_code,
            'amount' => (int) $payment->amount,
            'currency' => strtoupper((string) $payment->currency),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'provider' => $payment->provider->value,
            'brand_id' => $payment->brand_id,
        ];
    }

    /**
     * Written with the query builder so updated_at stays put: it is the cutoff and give up clock
     * for a payment that has no paid_at.
     *
     * @param  array<string, mixed>  $values
     */
    private function save(Payment $payment, array $values): void
    {
        DB::table('payments')->where('id', $payment->id)->update($values);
    }

    private function startsAt(): ?CarbonImmutable
    {
        foreach (['url', 'secret', 'source', 'start'] as $key) {
            if (trim((string) config('portal.'.$key)) === '') {
                return null;
            }
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', trim((string) config('portal.start')), config('app.timezone')) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}
