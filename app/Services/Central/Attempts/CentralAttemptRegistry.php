<?php

namespace App\Services\Central\Attempts;

use App\Enums\PaymentProvider;

/**
 * Picks the attempt mapper for a provider. A new provider must be added here.
 */
class CentralAttemptRegistry
{
    public function for(PaymentProvider $provider): AttemptMapper
    {
        return match ($provider) {
            PaymentProvider::Stripe,
            PaymentProvider::Revolut,
            PaymentProvider::Square,
            PaymentProvider::Viva,
            PaymentProvider::Whop,
            PaymentProvider::Clover,
            PaymentProvider::Dodo,
            PaymentProvider::Paddle => app(SharedLogMapper::class),
            PaymentProvider::Ziina => app(SharedLogMapper::class),
            PaymentProvider::Mpgs => app(MpgsMapper::class),
            PaymentProvider::Authorizenet => app(AuthorizenetMapper::class),
            PaymentProvider::Nmi => app(NmiMapper::class),
            PaymentProvider::Kurv => app(KurvMapper::class),
            PaymentProvider::Worldpay => app(WorldpayMapper::class),
        };
    }
}
