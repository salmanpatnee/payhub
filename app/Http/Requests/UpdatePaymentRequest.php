<?php

namespace App\Http\Requests;

use App\Enums\PaymentProvider;
use App\Enums\SupportedCurrency;
use App\Http\Requests\Concerns\ResolvesWhopPayment;
use App\Models\AuthorizenetAccount;
use App\Models\MpgsAccount;
use App\Models\NmiAccount;
use App\Models\Payment;
use App\Models\SquareAccount;
use App\Models\User;
use App\Models\UserPaymentAccount;
use App\Support\Countries;
use App\Support\CurrencySupportResolver;
use App\Support\ProviderAccountTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePaymentRequest extends FormRequest
{
    use ResolvesWhopPayment;

    public function authorize(): bool
    {
        // Pending-only + ownership gate is enforced in the controller via
        // Gate::authorize('update', $payment) using PaymentPolicy::update.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $user = $this->user();
        $isAgent = $user !== null && $user->hasRole('agent');

        return [
            // Agents may only reference brands/RMs mapped to them (prevents
            // horizontal escalation via a crafted request body).
            'brand_id' => ['required', 'integer', $isAgent
                ? Rule::exists('brand_user', 'brand_id')->where('user_id', $user->id)
                : 'exists:brands,id',
                // An archived brand is accepted only when it is the payment's own brand (spec 0022).
                Rule::exists('brands', 'id')->where(fn ($q) => $q->whereNull('archived_at')->orWhere('id', $this->route('payment')?->brand_id))],
            'relationship_manager_id' => ['required', 'integer', $isAgent
                ? Rule::exists('relationship_manager_user', 'relationship_manager_id')->where('user_id', $user->id)
                : 'exists:relationship_managers,id'],
            // Non-agents pick the account explicitly, which implies the provider.
            // Agents are routed server-side by currency (see agentAccountData()) so
            // neither field is required from them.
            'provider' => [Rule::requiredIf(! $isAgent), 'nullable', 'string', 'in:stripe,revolut,square,viva,clover,mpgs,authorizenet,whop,kurv,nmi,worldpay,dodo,paddle,ziina'],
            'account_id' => [
                Rule::requiredIf(! $isAgent),
                'nullable',
                'integer',
                Rule::exists($this->accountTable(), 'id')->where('is_active', true),
            ],
            'currency' => ['required', 'string', 'in:'.implode(',', SupportedCurrency::values()),
                function (string $attribute, mixed $value, \Closure $fail) use ($isAgent, $user): void {
                    if ($isAgent) {
                        if ($user === null || ! $this->agentHasActiveAccountForCurrency($user, $value)) {
                            $fail('No active payment account configured for this currency. Contact an admin.');
                        }

                        return;
                    }

                    $provider = $this->input('provider');
                    $accountCurrency = match ($provider) {
                        'square' => SquareAccount::find($this->input('account_id'))?->currency,
                        'authorizenet' => AuthorizenetAccount::find($this->input('account_id'))?->currency,
                        'nmi' => NmiAccount::find($this->input('account_id'))?->currency,
                        default => null,
                    };

                    $acceptsPkr = $provider === 'mpgs'
                        && (bool) MpgsAccount::find($this->input('account_id'))?->supports_pkr;

                    if (CurrencySupportResolver::supports($provider, $accountCurrency, $value, $acceptsPkr)) {
                        return;
                    }

                    if ($value === SupportedCurrency::PKR->value && ! in_array($provider, ['kurv', 'worldpay', 'ziina'], true)) {
                        $fail('PKR is only supported on MPGS accounts that accept PKR.');

                        return;
                    }

                    $fail(match ($provider) {
                        'viva' => 'Viva payments must be in GBP.',
                        'clover' => 'This Clover account only accepts USD payments.',
                        'kurv' => 'This Kurv account only accepts USD payments.',
                        'ziina' => 'This Ziina account only accepts USD and GBP payments.',
                        'worldpay' => 'This Worldpay account only accepts GBP payments.',
                        'authorizenet' => "This Authorize.net account only accepts {$accountCurrency} payments.",
                        'nmi' => 'This NMI account only accepts '.strtoupper((string) $accountCurrency).' payments.',
                        default => "This Square account only accepts {$accountCurrency} payments.",
                    });
                },
            ],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999.99',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $message = $this->dodoLimitFailure($value) ?? $this->paddleLimitFailure($value) ?? $this->ziinaLimitFailure($value);

                    if ($message !== null) {
                        $fail($message);
                    }
                },
            ],
            'client_name' => ['nullable', 'string', 'max:255'],
            'client_email' => [Rule::requiredIf(fn () => $this->resolvesToWhop() || $this->resolvesToKurv() || $this->resolvesToDodo() || $this->resolvesToPaddle()), 'nullable', 'email', 'regex:/@[^@\s]+\.[^@\s]{2,}$/', 'max:255'],
            'country' => ['nullable', 'string', Rule::in(array_keys(Countries::all()))],
            'service' => ['nullable', 'string', 'max:255'],
            'package' => ['nullable', 'string',
                'in:basic,standard,premium,platinum,diamond'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'client_email.email' => 'Enter a full email address, for example name@gmail.com.',
            'client_email.regex' => 'Enter a full email address, for example name@gmail.com.',
            'client_email.required' => match (true) {
                $this->resolvesToKurv() => 'Client email is required for Kurv payments.',
                $this->resolvesToDodo() => 'Client email is required for Dodo payments.',
                $this->resolvesToPaddle() => 'Client email is required for Paddle payments.',
                default => 'Client email is required for Whop payments.',
            },
        ];
    }

    /**
     * Once a charge may have started the client may already be paying the old values,
     * so amount, currency and account become read-only: Authorize.net after the first
     * token (spec 0006, AC-10), Whop after the first charge call (spec 0009, AC-6), Kurv once its payment link exists (spec 0010, AC-6), NMI after the first charge attempt (spec 0012, AC-13).
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $payment = $this->route('payment');

            if (! $payment instanceof Payment) {
                return;
            }

            [$provider, $accountColumn] = match (true) {
                $payment->provider === PaymentProvider::Authorizenet && $payment->authorizenet_first_attempt_at !== null => ['authorizenet', 'authorizenet_account_id'],
                $payment->provider === PaymentProvider::Whop && $payment->whop_charge_started_at !== null => ['whop', 'whop_account_id'],
                // Kurv (spec 0010, AC-6): locked from the first saved link until Kurv reports it closed.
                $payment->provider === PaymentProvider::Kurv && $payment->kurv_charge_started_at !== null && $payment->kurv_link_closed_at === null => ['kurv', 'kurv_account_id'],
                // NMI (spec 0012, AC-13): locked from the first charge attempt.
                $payment->provider === PaymentProvider::Nmi && $payment->nmi_first_attempt_at !== null => ['nmi', 'nmi_account_id'],
                // Worldpay (spec 0014, AC-7): locked for good from the first hosted page.
                $payment->provider === PaymentProvider::Worldpay && $payment->worldpay_charge_started_at !== null => ['worldpay', 'worldpay_account_id'],
                // Dodo (spec 0017, AC-8): locked for good from the first checkout session.
                $payment->provider === PaymentProvider::Dodo && $payment->dodo_session_id !== null => ['dodo', 'dodo_account_id'],
                // Paddle (spec 0019, AC-8): locked for good from the first transaction.
                $payment->provider === PaymentProvider::Paddle && $payment->paddle_transaction_id !== null => ['paddle', 'paddle_account_id'],
                // Ziina (spec 0024, AC-10): locked while any link is not closed.
                $payment->hasOpenZiinaLink() => ['ziina', 'ziina_account_id'],
                // Square: locked for good from the first charge call.
                $payment->provider === PaymentProvider::Square && $payment->square_charge_started_at !== null => ['square', 'square_account_id'],
                default => [null, null],
            };

            if ($provider === null) {
                return;
            }

            $brandChanged = in_array($provider, ['whop', 'kurv', 'nmi', 'worldpay', 'dodo', 'paddle', 'square', 'ziina'], true) && $this->input('brand_id') !== null
                && (int) $this->input('brand_id') !== $payment->brand_id;

            $changed = $brandChanged || (int) round(((float) $this->input('amount')) * 100) !== $payment->amount
                || $this->input('currency') !== $payment->currency
                || ($this->input('account_id') !== null
                    && (int) $this->input('account_id') !== $payment->{$accountColumn})
                || ($this->input('provider') !== null && $this->input('provider') !== $provider);

            if ($changed) {
                $validator->errors()->add('amount', 'This payment link was already opened by the client, so the amount, currency, account and brand can no longer be changed.');
            }
        }];
    }

    public function validated($key = null, $default = null): mixed
    {
        // SEC-02: Override so validated() always returns amount as integer cents.
        $data = parent::validated();
        $data['amount'] = (int) round($data['amount'] * 100);
        $data = $this->mapAccountColumns($data);

        if ($key !== null) {
            return data_get($data, $key, $default);
        }

        return $data;
    }

    /**
     * Map the unified provider/account_id pair onto the concrete FK columns.
     * provider/account_id may be null here for an agent (locked server-side
     * by the controller via agentAccountData()) — every FK simply lands null.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapAccountColumns(array $data): array
    {
        $provider = $data['provider'] ?? null;
        $accountId = isset($data['account_id']) ? (int) $data['account_id'] : null;
        unset($data['account_id']);

        $data['stripe_account_id'] = $provider === 'stripe' ? $accountId : null;
        $data['revolut_account_id'] = $provider === 'revolut' ? $accountId : null;
        $data['square_account_id'] = $provider === 'square' ? $accountId : null;
        $data['viva_account_id'] = $provider === 'viva' ? $accountId : null;
        $data['clover_account_id'] = $provider === 'clover' ? $accountId : null;
        $data['mpgs_account_id'] = $provider === 'mpgs' ? $accountId : null;
        $data['authorizenet_account_id'] = $provider === 'authorizenet' ? $accountId : null;
        $data['whop_account_id'] = $provider === 'whop' ? $accountId : null;
        $data['kurv_account_id'] = $provider === 'kurv' ? $accountId : null;
        $data['nmi_account_id'] = $provider === 'nmi' ? $accountId : null;
        $data['worldpay_account_id'] = $provider === 'worldpay' ? $accountId : null;
        $data['dodo_account_id'] = $provider === 'dodo' ? $accountId : null;
        $data['paddle_account_id'] = $provider === 'paddle' ? $accountId : null;
        $data['ziina_account_id'] = $provider === 'ziina' ? $accountId : null;

        return $data;
    }

    /**
     * Authoritative "can't submit a currency you don't have" check for agents:
     * the user must have an active user_payment_accounts row for the currency.
     */
    private function agentHasActiveAccountForCurrency(User $user, string $currency): bool
    {
        $account = UserPaymentAccount::where('user_id', $user->id)->where('currency', $currency)->first();

        if ($account === null) {
            return false;
        }

        $table = ProviderAccountTable::for($account->provider->value);

        return DB::table($table)->where('id', $account->account_id)->where('is_active', true)->exists();
    }

    private function accountTable(): string
    {
        return ProviderAccountTable::for($this->input('provider'));
    }
}
