<?php

namespace Database\Factories;

use App\Models\AuthorizenetAccount;
use App\Models\Brand;
use App\Models\CloverAccount;
use App\Models\KurvAccount;
use App\Models\ZiinaAccount;
use App\Models\MpgsAccount;
use App\Models\NmiAccount;
use App\Models\WorldpayAccount;
use App\Models\RevolutAccount;
use App\Models\SquareAccount;
use App\Models\StripeAccount;
use App\Models\User;
use App\Models\VivaAccount;
use App\Models\DodoAccount;
use App\Models\PaddleAccount;
use App\Models\WhopAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => Str::uuid(),
            'provider' => 'stripe',
            'brand_id' => Brand::factory(),
            'stripe_account_id' => StripeAccount::factory(),
            'revolut_account_id' => null,
            'square_account_id' => null,
            'viva_account_id' => null,
            'clover_account_id' => null,
            'mpgs_account_id' => null,
            'user_id' => User::factory(),
            'amount' => $this->faker->numberBetween(500, 100000),
            'currency' => $this->faker->randomElement(['usd', 'gbp']),
            'client_name' => $this->faker->name(),
            'client_email' => $this->faker->safeEmail(),
            'service' => $this->faker->sentence(3),
            'package' => $this->faker->randomElement([
                'basic', 'standard', 'premium',
                'platinum', 'diamond', null,
            ]),
            'note' => null,
            'status' => 'pending',
            'stripe_payment_intent_id' => null,
            'revolut_order_id' => null,
            'square_payment_id' => null,
            'viva_transaction_id' => null,
            'viva_order_code' => null,
            'clover_payment_id' => null,
            'mpgs_order_id' => null,
            'expires_at' => null,
            'paid_at' => null,
        ];
    }

    /**
     * A payment routed through Revolut instead of Stripe.
     */
    public function revolut(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'revolut',
            'stripe_account_id' => null,
            'revolut_account_id' => RevolutAccount::factory(),
        ]);
    }

    /**
     * Square-provider payment: nulls the Stripe account and attaches a Square account.
     */
    public function square(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'square',
            'stripe_account_id' => null,
            'square_account_id' => SquareAccount::factory(),
        ]);
    }

    /**
     * Viva-provider payment: nulls the Stripe account and attaches a Viva
     * account. Viva is GBP-only — currency is forced to 'gbp' to match the
     * platform rule enforced in Store/UpdatePaymentRequest.
     */
    public function viva(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'viva',
            'stripe_account_id' => null,
            'viva_account_id' => VivaAccount::factory(),
            'currency' => 'gbp',
        ]);
    }

    /**
     * Clover-provider payment: nulls the Stripe account and attaches a Clover
     * account. Clover is USD-only — currency is forced to 'usd' to match the
     * platform rule enforced in Store/UpdatePaymentRequest.
     */
    public function clover(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'clover',
            'stripe_account_id' => null,
            'clover_account_id' => CloverAccount::factory(),
            'currency' => 'usd',
        ]);
    }

    /**
     * MPGS-provider payment: nulls the Stripe account and attaches an MPGS
     * account. MPGS accounts accept USD and GBP, so currency is left to the
     * default.
     */
    public function mpgs(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'mpgs',
            'stripe_account_id' => null,
            'mpgs_account_id' => MpgsAccount::factory(),
        ]);
    }

    /**
     * Authorize.net payment: nulls the Stripe account and attaches an
     * Authorize.net account. Accounts are USD only.
     */
    public function authorizenet(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'authorizenet',
            'currency' => 'usd',
            'stripe_account_id' => null,
            'authorizenet_account_id' => AuthorizenetAccount::factory(),
        ]);
    }

    /**
     * Whop payment: nulls the Stripe account and attaches a Whop account.
     * Whop has no currency lock; the default currency from the factory stays.
     */
    public function whop(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'whop',
            'stripe_account_id' => null,
            'client_email' => 'client@example.com',
            'whop_account_id' => WhopAccount::factory(),
        ]);
    }

    /** Dodo payment: no currency lock, needs a client email. */
    public function dodo(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'dodo',
            'stripe_account_id' => null,
            'client_email' => 'client@example.com',
            'dodo_account_id' => DodoAccount::factory(),
        ]);
    }

    /** Paddle payment: no currency lock, needs a client email. */
    public function paddle(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'paddle',
            'stripe_account_id' => null,
            'client_email' => 'client@example.com',
            'paddle_account_id' => PaddleAccount::factory(),
        ]);
    }

    /** Ziina payment: nulls the Stripe account and attaches a Ziina account. */
    public function ziina(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'ziina',
            'currency' => 'usd',
            'stripe_account_id' => null,
            'ziina_account_id' => ZiinaAccount::factory(),
        ]);
    }

    /**
     * Kurv payment: nulls the Stripe account and attaches a Kurv account.
     * Kurv is USD only and needs a client email.
     */
    public function kurv(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'kurv',
            'currency' => 'usd',
            'stripe_account_id' => null,
            'client_email' => 'client@example.com',
            'kurv_account_id' => KurvAccount::factory(),
        ]);
    }

    /**
     * NMI payment: nulls the Stripe account and attaches an NMI account. A client email is
     * always set (NMI sends it as the billing email).
     */
    public function nmi(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'nmi',
            'currency' => 'usd',
            'stripe_account_id' => null,
            'client_email' => 'client@example.com',
            'nmi_account_id' => NmiAccount::factory(),
        ]);
    }

    /**
     * Worldpay payment: nulls the Stripe account and attaches a Worldpay account. GBP only;
     * a client email is optional and never sent to Worldpay.
     */
    public function worldpay(): static
    {
        return $this->state(fn (array $attributes): array => [
            'provider' => 'worldpay',
            'currency' => 'gbp',
            'stripe_account_id' => null,
            'worldpay_account_id' => WorldpayAccount::factory(),
        ]);
    }
}
