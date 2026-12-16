<?php

namespace App\Services\Central;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use App\Services\Central\Attempts\CentralAttemptRegistry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Reply body for GET /api/central/v1/customers/history (contract v1).
 * Returns null when the email has no non deleted payment.
 */
class CentralCustomerHistory
{
    public function __construct(
        private readonly CentralWindows $windows,
        private readonly CentralAttemptRegistry $attempts,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function build(string $email): ?array
    {
        $matching = fn () => Payment::query()->whereRaw('lower(trim(client_email)) = ?', [$email]);

        $paymentsTotal = $matching()->count();
        if ($paymentsTotal === 0) {
            return null;
        }

        $now = $this->windows->now();
        $paymentsCap = (int) config('central.customers.payments_cap');
        $attemptsCap = (int) config('central.customers.attempts_cap');

        $payments = $matching()->with('brand:id,name')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit($paymentsCap)->get()
            ->map(fn (Payment $payment): array => $this->payment($payment, $attemptsCap))
            ->all();

        return [
            'contract_version' => 'v1',
            'deployment' => [
                'key' => config('central.deployment_key'),
                'name' => config('central.deployment_name') ?: config('app.name'),
                'app_release' => config('sentry.release') ?: null,
            ],
            'generated_at' => $now->toIso8601String(),
            'timezone' => (string) config('central.timezone'),
            'customer' => $this->customer($email, $matching),
            'payments_total' => $paymentsTotal,
            'payments' => $payments,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function customer(string $email, callable $matching): array
    {
        $completed = fn () => $matching()->where('status', 'completed')->whereNotNull('paid_at');

        $paid = $completed()->selectRaw('currency, sum(amount) as cents')->groupBy('currency')->pluck('cents', 'currency');
        $perCurrency = array_fill_keys(config('central.currencies'), 0);
        foreach ($paid as $currency => $cents) {
            $perCurrency[strtolower((string) $currency)] = (int) $cents;
        }

        $latest = $completed()->orderByDesc('paid_at')->orderByDesc('id')->first()
            ?? $matching()->orderByDesc('created_at')->orderByDesc('id')->first();

        return [
            'email' => $email,
            'name' => filled($latest?->client_name) ? $latest->client_name : null,
            'payments_count' => $completed()->count(),
            'paid' => $perCurrency,
            'first_paid_at' => $this->iso($completed()->min('paid_at')),
            'last_paid_at' => $this->iso($completed()->max('paid_at')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(Payment $payment, int $attemptsCap): array
    {
        $provider = $payment->provider instanceof PaymentProvider ? $payment->provider : null;
        $attempts = $provider !== null
            ? $this->attempts->for($provider)->attempts($payment, $attemptsCap)
            : ['total' => 0, 'rows' => []];

        return [
            'reference' => $payment->reference_code === null ? null : '#'.str_pad((string) $payment->reference_code, 6, '0', STR_PAD_LEFT),
            'brand' => $payment->brand?->name,
            'provider' => $provider?->value,
            'amount' => (int) $payment->amount,
            'currency' => strtolower((string) $payment->currency),
            'status' => (string) $payment->status,
            'expired' => $payment->status === 'pending' && $payment->expires_at !== null && $payment->expires_at->isPast(),
            'created_at' => $this->iso($payment->created_at),
            'paid_at' => $this->iso($payment->paid_at),
            'attempts_total' => $attempts['total'],
            'attempts' => $attempts['rows'],
        ];
    }

    private function iso(CarbonInterface|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $time = $value instanceof CarbonInterface ? $value : CarbonImmutable::parse($value, config('app.timezone'));

        return $time->copy()->setTimezone((string) config('central.timezone'))->toIso8601String();
    }
}
