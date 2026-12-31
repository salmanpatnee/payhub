<?php

namespace App\Support;

class ProviderAccountTable
{
    public static function for(?string $provider): string
    {
        return match ($provider) {
            'revolut' => 'revolut_accounts',
            'square' => 'square_accounts',
            'viva' => 'viva_accounts',
            'clover' => 'clover_accounts',
            'mpgs' => 'mpgs_accounts',
            'authorizenet' => 'authorizenet_accounts',
            'whop' => 'whop_accounts',
            'kurv' => 'kurv_accounts',
            'nmi' => 'nmi_accounts',
            'worldpay' => 'worldpay_accounts',
            'dodo' => 'dodo_accounts',
            'paddle' => 'paddle_accounts',
            'ziina' => 'ziina_accounts',
            default => 'stripe_accounts',
        };
    }
}
