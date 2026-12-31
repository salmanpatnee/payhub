<?php

namespace App\Enums;

enum PaymentProvider: string
{
    case Stripe = 'stripe';
    case Revolut = 'revolut';
    case Square = 'square';
    case Viva = 'viva';
    case Clover = 'clover';
    case Mpgs = 'mpgs';
    case Authorizenet = 'authorizenet';
    case Whop = 'whop';
    case Kurv = 'kurv';
    case Nmi = 'nmi';
    case Worldpay = 'worldpay';
    case Dodo = 'dodo';
    case Paddle = 'paddle';
    case Ziina = 'ziina';

    public function label(): string
    {
        return match ($this) {
            self::Stripe => 'Stripe',
            self::Revolut => 'Revolut',
            self::Square => 'Square',
            self::Viva => 'Viva',
            self::Clover => 'Clover',
            self::Mpgs => 'MPGS',
            self::Authorizenet => 'Authorize.net',
            self::Whop => 'Whop',
            self::Kurv => 'Kurv',
            self::Nmi => 'NMI',
            self::Worldpay => 'Worldpay',
            self::Dodo => 'Dodo',
            self::Paddle => 'Paddle',
            self::Ziina => 'Ziina',
        };
    }
}
