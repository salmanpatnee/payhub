<?php

namespace App\Http\Requests;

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

class StorePaymentRequest extends FormRequest
{
    use ResolvesWhopPayment;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Payment::class) ?? false;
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
                // A brand archived in PayHub Central takes no new payments (spec 0022).
                Rule::exists('brands', 'id')->whereNull('archived_at')],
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
            'client_name' => ['required', 'string', 'max:255'],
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

    public function validated($key = null, $default = null): mixed
    {
        // SEC-02: Override so validated() always returns amount as integer cents.
        // passedValidation()/merge() only updates the input bag, not the validator snapshot.
        // Overriding validated() is the only reliable way to guarantee the controller
        // never sees a raw decimal amount.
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
