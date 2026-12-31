<?php

namespace App\Http\Requests\Concerns;

use App\Models\DodoAccount;
use App\Models\UserPaymentAccount;

/**
 * Shared by StorePaymentRequest and UpdatePaymentRequest (spec 0009, AC-4).
 */
trait ResolvesWhopPayment
{
    /**
     * True when this request will end up on a Whop account: an admin or account user
     * picked Whop, or an agent's slot for the chosen currency is a Whop account.
     * Whop payments need a client email because the pay page never asks for one.
     */
    private function resolvesToWhop(): bool
    {
        return $this->resolvesToProvider('whop');
    }

    /**
     * Same check for Kurv (spec 0010, AC-2): the Kurv pay page never asks for an email either,
     * and Kurv needs one to create the payment request.
     */
    private function resolvesToKurv(): bool
    {
        return $this->resolvesToProvider('kurv');
    }

    /** Same check for Dodo (spec 0017, AC-3): the Dodo pay page never asks for an email either. */
    private function resolvesToDodo(): bool
    {
        return $this->resolvesToProvider('dodo');
    }

    /** Same check for Paddle (spec 0019, AC-3): the Paddle frame is prefilled with the client's email. */
    private function resolvesToPaddle(): bool
    {
        return $this->resolvesToProvider('paddle');
    }

    /** Ziina's smallest amount per currency (spec 0024, AC-15), else null. */
    private function ziinaLimitFailure(mixed $amount): ?string
    {
        if (! $this->resolvesToProvider('ziina') || ! is_numeric($amount)) {
            return null;
        }

        $currency = strtolower((string) $this->input('currency'));
        $minimum = config("services.ziina.minimums.{$currency}");

        if ($minimum === null || (int) round(((float) $amount) * 100) >= $minimum) {
            return null;
        }

        return 'A Ziina payment must be at least '.($currency === 'gbp' ? '£' : '$').number_format($minimum / 100, 2).'.';
    }

    /**
     * Paddle's amount limits (spec 0019, AC-3): the sandbox minimum per currency and PayHub's own maximum.
     * Returns a plain message when the request must be refused, else null.
     */
    private function paddleLimitFailure(mixed $amount): ?string
    {
        if (! $this->resolvesToPaddle() || ! is_numeric($amount)) {
            return null;
        }

        $currency = strtolower((string) $this->input('currency'));
        $minimum = config("services.paddle.minimums.{$currency}");
        $maximum = config("services.paddle.maximums.{$currency}");

        // Any other currency is refused by the currency rule.
        if ($minimum === null || $maximum === null) {
            return null;
        }

        $cents = (int) round(((float) $amount) * 100);
        $symbol = $currency === 'gbp' ? '£' : '$';

        if ($cents < $minimum) {
            return 'A Paddle payment must be at least '.$symbol.number_format($minimum / 100, 2).'.';
        }

        if ($cents > $maximum) {
            return 'A Paddle payment cannot be more than '.$symbol.number_format($maximum / 100, 2).'.';
        }

        return null;
    }

    /**
     * Dodo's amount limits and the saved product id for the currency (spec 0017, AC-3).
     * Returns a plain message when the request must be refused, else null.
     */
    private function dodoLimitFailure(mixed $amount): ?string
    {
        if (! $this->resolvesToDodo() || ! is_numeric($amount)) {
            return null;
        }

        $currency = strtolower((string) $this->input('currency'));
        $minimum = config("services.dodo.minimums.{$currency}");
        $maximum = config("services.dodo.maximums.{$currency}");

        // Any other currency is refused by the currency rule.
        if ($minimum === null || $maximum === null) {
            return null;
        }

        $cents = (int) round(((float) $amount) * 100);
        $symbol = $currency === 'gbp' ? '£' : '$';

        if ($cents < $minimum) {
            return 'A Dodo payment must be at least '.$symbol.number_format($minimum / 100, 2).'.';
        }

        if ($cents > $maximum) {
            return 'A Dodo payment cannot be more than '.$symbol.number_format($maximum / 100, 2).'.';
        }

        $user = $this->user();
        $accountId = $user !== null && $user->hasRole('agent')
            ? UserPaymentAccount::where('user_id', $user->id)->where('currency', $currency)->where('provider', 'dodo')->value('account_id')
            : $this->input('account_id');

        $account = $accountId !== null ? DodoAccount::find($accountId) : null;

        if ($account !== null && $account->productIdFor($currency) === null) {
            return 'This Dodo account has no '.strtoupper($currency).' product saved. Ask an admin to add it.';
        }

        return null;
    }

    private function resolvesToProvider(string $provider): bool
    {
        $user = $this->user();

        if ($user !== null && $user->hasRole('agent')) {
            return UserPaymentAccount::where('user_id', $user->id)
                ->where('currency', $this->input('currency'))
                ->where('provider', $provider)
                ->exists();
        }

        return $this->input('provider') === $provider;
    }
}
