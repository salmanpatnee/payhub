<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Enums\SupportedCurrency;
use App\Exports\PaymentsExport;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Requests\UpdatePaymentRequest;
use App\Models\AuthorizenetAccount;
use App\Models\Brand;
use App\Models\CloverAccount;
use App\Models\DodoAccount;
use App\Models\PaddleAccount;
use App\Models\KurvAccount;
use App\Models\MpgsAccount;
use App\Models\NmiAccount;
use App\Models\WorldpayAccount;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\WorldpayChargeAttempt;
use App\Models\RelationshipManager;
use App\Models\RevolutAccount;
use App\Models\SquareAccount;
use App\Models\StripeAccount;
use App\Models\User;
use App\Models\VivaAccount;
use App\Models\WhopAccount;
use App\Models\ZiinaAccount;
use App\Services\CardLock\CardLockGuard;
use App\Services\Dodo\DodoSessionGuard;
use App\Services\Paddle\PaddleTransactionCanceller;
use App\Support\Countries;
use App\Support\ProviderAccountTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $user = auth()->user();
        $isAdmin = $user->hasRole('admin');
        $isAccount = $user->hasRole('account');
        $canViewAll = $isAdmin || $isAccount;

        $query = $this->filteredPaymentsQuery($request, $user);

        return Inertia::render('payments/Index', [
            'payments' => $query->paginate(20)->through(fn (Payment $p) => [
                'id' => $p->id,
                'uuid' => $p->uuid,
                'short_code' => $p->short_code,
                'reference_code' => $p->formattedReferenceCode(),
                'reference_slug' => $p->urlReference(),
                'amount' => $p->amount,
                'currency' => $p->currency,
                'brand_name' => $p->brand->name,
                'provider' => $p->provider->value,
                'is_test' => $p->currentZiinaIntent()?->is_test ?? false,
                'country_name' => Countries::name($p->country),
                'relationship_manager_name' => $p->relationshipManager?->name,
                'status' => $p->status,
                'created_at' => $p->created_at->toISOString(),
                'client_email' => $p->client_email,
                'client_name' => $p->client_name,
                'card_locked_until' => $isAdmin && $p->isCardLocked() ? $p->card_locked_until->toIso8601String() : null,
            ]),
            'filters' => $request->only(['brand_id', 'country', 'provider', 'relationship_manager_id', 'status', 'from', 'to', 'search', 'received']),
            'brands' => $canViewAll
                ? Brand::orderBy('name')->get(['id', 'name'])
                : [],
            'countries' => Countries::options(),
            'isAdmin' => $isAdmin,
            'readOnly' => $isAccount,
            'canExport' => $canViewAll,
            'canViewStripeAccount' => $canViewAll,
            'relationshipManagers' => RelationshipManager::where(
                fn ($q) => $q->where('is_active', true)->orWhere('id', $request->relationship_manager_id)
            )->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Build the role-scoped, filtered payments query shared by the index listing
     * and the Excel export so both always return an identical set of rows.
     *
     * The non-admin user_id scope is applied unconditionally, so even if a
     * non-admin sends brand_id/stripe_account_id in the URL they can only ever
     * see their own payments (T-07-01, ASVS V4 horizontal privilege escalation).
     */
    private function filteredPaymentsQuery(Request $request, User $user): Builder
    {
        $canViewAll = $user->hasRole('admin') || $user->hasRole('account');

        $query = Payment::with(['brand', 'stripeAccount', 'revolutAccount', 'squareAccount', 'vivaAccount', 'cloverAccount', 'mpgsAccount', 'authorizenetAccount', 'whopAccount', 'kurvAccount', 'nmiAccount', 'worldpayAccount', 'dodoAccount', 'paddleAccount', 'ziinaAccount', 'ziinaIntents', 'user', 'relationshipManager'])
            ->orderByDesc('created_at');

        if (! $canViewAll) {
            $query->where('user_id', $user->id);
        }

        // "Received in this period" (same rule as the dashboard): with a date range set, show
        // completed payments by the day they were paid (created day when paid_at is empty).
        $received = $request->boolean('received') && ($request->from || $request->to);

        return $query
            ->when($request->brand_id, fn ($q, $v) => $q->where('brand_id', $v))
            ->when($request->country, fn ($q, $v) => $q->where('country', $v))
            ->when($request->provider, fn ($q, $v) => $q->where('provider', $v))
            ->when($request->relationship_manager_id, fn ($q, $v) => $q->where('relationship_manager_id', $v))
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($received, fn ($q) => $q->where('status', 'completed'))
            ->when($request->from, fn ($q, $v) => $received
                ? $q->whereRaw('DATE(COALESCE(paid_at, created_at)) >= ?', [$v])
                : $q->whereDate('created_at', '>=', $v))
            ->when($request->to, fn ($q, $v) => $received
                ? $q->whereRaw('DATE(COALESCE(paid_at, created_at)) <= ?', [$v])
                : $q->whereDate('created_at', '<=', $v))
            ->when($request->search, fn ($q, $v) => $q->where(function ($inner) use ($v): void {
                $inner->where('client_name', 'LIKE', "%{$v}%")
                    ->orWhere('client_email', 'LIKE', "%{$v}%")
                    ->orWhere('uuid', 'LIKE', strtolower($v).'%')
                    // Paddle transaction id (spec 0019, AC-4): exact match, so an operator can paste it from Paddle.
                    ->orWhere('paddle_transaction_id', trim($v))
                    // Ziina intent id (spec 0024): exact match on any link made for the payment.
                    ->orWhereHas('ziinaIntents', fn ($intent) => $intent->where('intent_id', trim($v)));

                $refSearch = trim($v);
                // Strip account prefix (e.g. "SPER-001254" → "001254")
                if (str_contains($refSearch, '-')) {
                    $refSearch = substr($refSearch, strpos($refSearch, '-') + 1);
                }
                $refSearch = ltrim(ltrim($refSearch, '#'), '0');
                if ($refSearch !== '' && ctype_digit($refSearch)) {
                    $inner->orWhere('reference_code', (int) $refSearch);
                }

                // Amount: "1000", "1000.00", "$1,000.00" all match 100000 cents.
                $amountSearch = preg_replace('/[\s,$£]|[a-z]{3}/i', '', $v);
                if (preg_match('/^\d+(\.\d{1,2})?$/', $amountSearch) === 1) {
                    $inner->orWhere('amount', (int) round((float) $amountSearch * 100));
                }
            }));
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('export', Payment::class);

        $query = $this->filteredPaymentsQuery($request, auth()->user());

        return Excel::download(
            new PaymentsExport($query),
            'payments-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    public function create(): Response|RedirectResponse
    {
        Gate::authorize('create', Payment::class);

        /** @var User $user */
        $user = auth()->user();

        $options = $this->formOptions($user);

        if ($options instanceof RedirectResponse) {
            return $options;
        }

        return Inertia::render('payments/Create', $options + ['defaults' => $this->formDefaults($options)]);
    }

    /**
     * The configured default brand and payment account (config/payments.php),
     * kept only when this user can actually pick them in the form.
     *
     * @param  array{brands: mixed, accounts: mixed, isAccountLocked: bool}  $options
     * @return array{brand_id: ?int, account: ?string}
     */
    private function formDefaults(array $options): array
    {
        $brandId = null;
        $slug = config('payments.defaults.brand');

        if (is_string($slug) && $slug !== '') {
            $id = Brand::active()->where('slug', $slug)->value('id');

            if ($id !== null && collect($options['brands'])->contains('id', $id)) {
                $brandId = (int) $id;
            }
        }

        $account = null;
        $configured = config('payments.defaults.account');

        if (! $options['isAccountLocked'] && is_string($configured) && $configured !== '') {
            $found = collect($options['accounts'])->contains(
                fn (array $a) => "{$a['provider']}:{$a['id']}" === $configured,
            );

            $account = $found ? $configured : null;
        }

        return ['brand_id' => $brandId, 'account' => $account];
    }

    /**
     * Load the brand / payment account / relationship manager options for the
     * create and edit forms. Agents are restricted to their assigned resources;
     * returns a RedirectResponse if the agent has no payment accounts at all,
     * or no brands/RMs.
     *
     * The account list is a union of active Stripe, Revolut, Square and Viva
     * accounts, each tagged with its provider — the selector implies the
     * provider on submit. Agents don't use this list (they're routed by
     * currency); instead they get agentCurrencies, one entry per
     * SupportedCurrency flagging whether that currency is usable.
     *
     * Archived brands (spec 0022) are hidden, except the payment's current brand ($currentBrandId),
     * so an old payment can still be edited.
     *
     * Inactive relationship managers are hidden from selection, except the
     * payment's currently-assigned RM ($currentRmId) which is always included
     * so historical records remain editable.
     *
     * @return array{brands: mixed, accounts: mixed, agentCurrencies: mixed, isAccountLocked: bool, relationshipManagers: mixed}|RedirectResponse
     */
    private function formOptions(User $user, ?int $currentRmId = null, ?int $currentBrandId = null): array|RedirectResponse
    {
        if ($user->hasRole('agent')) {
            if ($user->paymentAccounts->isEmpty()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'No payment account assigned. Contact an admin.']);

                return redirect()->route('payments.index');
            }

            $brands = $user->brands()
                ->where(fn ($q) => $q->whereNull('brands.archived_at')->orWhere('brands.id', $currentBrandId))
                ->orderBy('name')->get(['brands.id', 'name']);
            $relationshipManagers = $user->relationshipManagers()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('relationship_managers.id', $currentRmId))
                ->orderBy('name')
                ->get(['relationship_managers.id', 'name']);

            if ($brands->isEmpty() || $relationshipManagers->isEmpty()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'No brands or relationship managers assigned. Contact an admin.']);

                return redirect()->route('payments.index');
            }

            $accounts = [];
            $agentCurrencies = $this->agentCurrencyOptions($user);
            $isAccountLocked = true;
        } else {
            $accounts = $this->activeAccountOptions();
            $agentCurrencies = [];
            $isAccountLocked = false;
            $brands = Brand::where(fn ($q) => $q->whereNull('archived_at')->orWhere('id', $currentBrandId))
                ->orderBy('name')->get(['id', 'name']);
            $relationshipManagers = RelationshipManager::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $currentRmId))
                ->orderBy('name')
                ->get(['id', 'name']);
        }

        return [
            'brands' => $brands,
            'accounts' => $accounts,
            'agentCurrencies' => $agentCurrencies,
            'isAccountLocked' => $isAccountLocked,
            'relationshipManagers' => $relationshipManagers,
            'countries' => Countries::options(),
        ];
    }

    /**
     * Per-currency availability for an agent's payment-currency selector:
     * one entry per SupportedCurrency flagging whether it's usable and, if
     * not, why (unconfigured vs. the configured account being deactivated).
     *
     * @return Collection<int, array{currency: string, enabled: bool, reason: ?string}>
     */
    private function agentCurrencyOptions(User $user): Collection
    {
        // PKR is opt-in: an agent only sees it once an admin has assigned them a PKR slot
        // (an MPGS account with supports_pkr). USD and GBP always show, enabled or not.
        $currencies = collect(SupportedCurrency::cases())->filter(
            fn (SupportedCurrency $currency) => $currency !== SupportedCurrency::PKR
                || $user->paymentAccounts->contains(fn ($account) => $account->currency === SupportedCurrency::PKR)
        );

        return $currencies->map(function (SupportedCurrency $currency) use ($user) {
            $account = $user->paymentAccounts->firstWhere('currency', $currency->value);

            if ($account === null) {
                return ['currency' => $currency->value, 'enabled' => false, 'reason' => 'No account configured for this currency.'];
            }

            $table = ProviderAccountTable::for($account->provider->value);
            $isActive = DB::table($table)->where('id', $account->account_id)->where('is_active', true)->exists();

            if (! $isActive) {
                return ['currency' => $currency->value, 'enabled' => false, 'reason' => 'Account inactive, contact an admin.'];
            }

            return ['currency' => $currency->value, 'enabled' => true, 'reason' => null];
        })->values();
    }

    /**
     * Union of active Stripe + Revolut + Square accounts as
     * { id, account_name, provider }.
     *
     * @return Collection<int, array{id: int, account_name: string, provider: string}>
     */
    private function activeAccountOptions(): Collection
    {
        $stripe = StripeAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (StripeAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'stripe']);

        $revolut = RevolutAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (RevolutAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'revolut']);

        $square = SquareAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name', 'currency'])
            ->map(fn (SquareAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'square', 'currency' => $a->currency]);

        $viva = VivaAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (VivaAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'viva', 'currency' => 'gbp']);

        $clover = CloverAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (CloverAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'clover', 'currency' => 'usd']);

        $mpgs = MpgsAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name', 'supports_pkr'])
            ->map(fn (MpgsAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'mpgs', 'supports_pkr' => $a->supports_pkr]);

        $authorizenet = AuthorizenetAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name', 'currency'])
            ->map(fn (AuthorizenetAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'authorizenet', 'currency' => $a->currency]);

        $whop = WhopAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (WhopAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'whop']);

        $kurv = KurvAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (KurvAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'kurv', 'currency' => 'usd']);

        $nmi = NmiAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name', 'currency'])
            ->map(fn (NmiAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'nmi', 'currency' => $a->currency]);

        $worldpay = WorldpayAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (WorldpayAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'worldpay', 'currency' => 'gbp']);

        // Dodo has no account currency: its USD and GBP product ids are checked when the payment is saved (spec 0017, AC-3).
        $dodo = DodoAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (DodoAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'dodo']);

        // Paddle has no account currency either: one product serves USD and GBP (spec 0019, AC-3).
        $paddle = PaddleAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (PaddleAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'paddle']);

        $ziina = ZiinaAccount::where('is_active', true)->orderBy('account_name')->get(['id', 'account_name', 'is_test_mode'])
            ->map(fn (ZiinaAccount $a) => ['id' => $a->id, 'account_name' => $a->account_name, 'provider' => 'ziina', 'is_test_mode' => $a->is_test_mode]);

        return $stripe->concat($revolut)->concat($square)->concat($viva)->concat($clover)->concat($mpgs)->concat($authorizenet)->concat($whop)->concat($kurv)->concat($nmi)->concat($worldpay)->concat($dodo)->concat($paddle)->concat($ziina)->values();
    }

    /**
     * Resolve an agent's locked provider/account FK columns for the given
     * currency from their per-currency assignment. Returns null if the agent
     * has no account configured for this currency, or the configured account
     * has since been deactivated — the caller must reject the request; this
     * is a race-condition defense, the real block is StorePaymentRequest /
     * UpdatePaymentRequest's currency validation.
     *
     * Every branch is explicit (including the Square case, which previously sat
     * in an implicit else) so adding a 5th provider later can't silently land in
     * whichever branch happens to be last — see CLAUDE.md's warning about the
     * two Square CSV export bugs caused by exactly this pattern.
     *
     * @return array{provider: string, stripe_account_id: ?int, revolut_account_id: ?int, square_account_id: ?int, viva_account_id: ?int, clover_account_id: ?int, mpgs_account_id: ?int, authorizenet_account_id: ?int, whop_account_id: ?int, kurv_account_id: ?int, nmi_account_id: ?int, worldpay_account_id: ?int, dodo_account_id: ?int, paddle_account_id: ?int, ziina_account_id: ?int}|null
     */
    private function agentAccountData(User $user, string $currency): ?array
    {
        $account = $user->paymentAccounts()->where('currency', $currency)->first();

        if ($account === null) {
            return null;
        }

        $provider = $account->provider->value;
        $table = ProviderAccountTable::for($provider);
        $isActive = DB::table($table)->where('id', $account->account_id)->where('is_active', true)->exists();

        if (! $isActive) {
            return null;
        }

        return [
            'provider' => $provider,
            'stripe_account_id' => $provider === 'stripe' ? $account->account_id : null,
            'revolut_account_id' => $provider === 'revolut' ? $account->account_id : null,
            'square_account_id' => $provider === 'square' ? $account->account_id : null,
            'viva_account_id' => $provider === 'viva' ? $account->account_id : null,
            'clover_account_id' => $provider === 'clover' ? $account->account_id : null,
            'mpgs_account_id' => $provider === 'mpgs' ? $account->account_id : null,
            'authorizenet_account_id' => $provider === 'authorizenet' ? $account->account_id : null,
            'whop_account_id' => $provider === 'whop' ? $account->account_id : null,
            'kurv_account_id' => $provider === 'kurv' ? $account->account_id : null,
            'nmi_account_id' => $provider === 'nmi' ? $account->account_id : null,
            'worldpay_account_id' => $provider === 'worldpay' ? $account->account_id : null,
            'dodo_account_id' => $provider === 'dodo' ? $account->account_id : null,
            'paddle_account_id' => $provider === 'paddle' ? $account->account_id : null,
            'ziina_account_id' => $provider === 'ziina' ? $account->account_id : null,
        ];
    }

    public function store(StorePaymentRequest $request): RedirectResponse
    {
        // SEC-02: amount is integer cents from StorePaymentRequest::validated().
        // user_id and status are NEVER from the request.
        $data = $request->validated();

        /** @var User $user */
        $user = auth()->user();

        if ($user->hasRole('agent')) {
            $accountData = $this->agentAccountData($user, $data['currency']);

            abort_if($accountData === null, 422, 'No active payment account configured for this currency.');

            $data = [...$data, ...$accountData];
        }

        $payment = $this->createPaymentWithRetry([
            ...$data,
            'user_id' => $user->id,
            'status' => 'pending',
            'expires_at' => null,
        ]);

        return redirect()->route('payments.show', $payment);
    }

    /**
     * Create a payment inside a transaction so the reference_code lock
     * (Payment::creating) is held through the INSERT. Retries on the rare
     * residual reference_code collision, regenerating the code each attempt.
     */
    private function createPaymentWithRetry(array $attributes, int $maxAttempts = 5): Payment
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => Payment::create($attributes));
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= $maxAttempts || ! str_contains($e->getMessage(), 'payments_reference_code_unique')) {
                    throw $e;
                }
                unset($attributes['reference_code']); // force regeneration by the creating hook
            }
        }
    }

    public function edit(Payment $payment): Response|RedirectResponse
    {
        Gate::authorize('update', $payment);

        /** @var User $user */
        $user = auth()->user();

        $options = $this->formOptions($user, $payment->relationship_manager_id, $payment->brand_id);

        if ($options instanceof RedirectResponse) {
            return $options;
        }

        return Inertia::render('payments/Edit', [
            ...$options,
            'payment' => [
                'uuid' => $payment->uuid,
                'brand_id' => $payment->brand_id,
                'provider' => $payment->provider->value,
                'account_id' => $payment->stripe_account_id ?? $payment->revolut_account_id ?? $payment->square_account_id ?? $payment->viva_account_id ?? $payment->clover_account_id ?? $payment->mpgs_account_id ?? $payment->authorizenet_account_id ?? $payment->whop_account_id ?? $payment->kurv_account_id ?? $payment->nmi_account_id ?? $payment->worldpay_account_id ?? $payment->dodo_account_id ?? $payment->paddle_account_id ?? $payment->ziina_account_id,
                'relationship_manager_id' => $payment->relationship_manager_id,
                'currency' => $payment->currency,
                // Cents → decimal string for the amount input.
                'amount' => number_format($payment->amount / 100, 2, '.', ''),
                'client_name' => $payment->client_name,
                'client_email' => $payment->client_email,
                'service' => $payment->service,
                'package' => $payment->package,
                'note' => $payment->note,
                'country' => $payment->country,
            ],
        ]);
    }

    public function update(UpdatePaymentRequest $request, Payment $payment): RedirectResponse
    {
        // PaymentPolicy::update gates this to admin|creator AND status='pending'.
        Gate::authorize('update', $payment);

        // SEC-02: amount is integer cents from UpdatePaymentRequest::validated().
        $data = $request->validated();

        /** @var User $user */
        $user = auth()->user();

        if ($user->hasRole('agent')) {
            $accountData = $this->agentAccountData($user, $data['currency']);

            abort_if($accountData === null, 422, 'No active payment account configured for this currency.');

            $data = [...$data, ...$accountData];
        }

        // status and user_id are never updated here. Provider transaction ids are only
        // ever cleared, never set — see clearStaleProviderTransactionIds().
        $data = [...$data, ...$this->clearStaleProviderTransactionIds($payment, $data), ...$this->clearClosedKurvLink($payment, $data)];

        // Ziina (spec 0024, AC-10): the check and the save run under the checkout lock, so a link cannot be made in between.
        if ($payment->provider === PaymentProvider::Ziina) {
            $lock = Cache::lock('ziina:checkout:'.$payment->id, (int) config('services.ziina.lock_seconds', 60));

            if (! $lock->get()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment is being prepared for checkout. Try again in a moment.']);

                return redirect()->back();
            }

            try {
                $payment->refresh();
                $locked = ['amount', 'currency', 'brand_id', 'ziina_account_id'];

                if ($payment->hasOpenZiinaLink() && collect($locked)->contains(fn (string $key) => array_key_exists($key, $data) && $data[$key] != $payment->{$key})) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has an open Ziina link, so the amount, currency, account and brand cannot change.']);

                    return redirect()->back();
                }

                Gate::authorize('update', $payment);
                $payment->update($data);
            } finally {
                $lock->release();
            }
        } else {
            $payment->update($data);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment updated.']);

        return redirect()->route('payments.show', $payment);
    }

    /**
     * A provider transaction (Stripe PaymentIntent, Revolut order, Square payment) is
     * scoped to the account that created it. When an edit moves the payment to another
     * account — or to another provider entirely — the stored id is left dangling and
     * every later lookup against the new account 404s. Null it so the client pay page
     * mints a fresh transaction on the account the payment now belongs to.
     *
     * @param  array<string, mixed>  $data  the incoming attributes, post agent lock-in
     * @return array<string, null>
     */
    private function clearStaleProviderTransactionIds(Payment $payment, array $data): array
    {
        $columns = [
            'stripe_account_id' => ['stripe_payment_intent_id'],
            'revolut_account_id' => ['revolut_order_id'],
            // Square's payment id and lookup times belong to the account that made them.
            'square_account_id' => ['square_payment_id', 'square_charge_started_at', 'square_last_lookup_at'],
            // Viva has two ids scoped to the account: the order code (set when the pay
            // page creates the order) and the transaction id (set by the webhook).
            'viva_account_id' => ['viva_order_code', 'viva_transaction_id'],
            // Clover's charge id, set by whichever path (the synchronous charge
            // handler or the resolver job) first completes the payment.
            'clover_account_id' => ['clover_payment_id'],
            // MPGS's winning attempt order id, set by whichever path first completes the payment.
            'mpgs_account_id' => ['mpgs_order_id'],
            // Authorize.net's transaction id, set by whichever path first resolves the payment.
            'authorizenet_account_id' => ['authorizenet_transaction_id'],
            // Whop's payment id, set by the completing webhook.
            'whop_account_id' => ['whop_payment_id'],
            // The Kurv request id, payment id and saved hosted link belong to the account that made them.
            'kurv_account_id' => ['kurv_request_id', 'kurv_payment_url', 'kurv_payment_id', 'kurv_charge_started_at', 'kurv_last_lookup_at', 'kurv_link_closed_at'],
            // NMI's order id, transaction id and attempt times belong to the account that made them.
            'nmi_account_id' => ['nmi_order_id', 'nmi_transaction_id', 'nmi_first_attempt_at', 'nmi_last_attempt_at'],
            // Worldpay's payment id and lookup times belong to the account that made them.
            'worldpay_account_id' => ['worldpay_payment_id', 'worldpay_charge_started_at', 'worldpay_last_lookup_at'],
            // Dodo's session and payment id belong to the account that made them.
            'dodo_account_id' => ['dodo_session_id', 'dodo_checkout_url', 'dodo_session_expires_at', 'dodo_payment_id'],
            // Paddle's transaction id belongs to the account that made it.
            'paddle_account_id' => ['paddle_transaction_id'],
            // The paying intent belongs to the account that made it.
            'ziina_account_id' => ['ziina_intent_id'],
        ];

        $cleared = [];

        foreach ($columns as $accountColumn => $transactionColumns) {
            $incoming = $data[$accountColumn] ?? null;

            if ($payment->{$accountColumn} === $incoming) {
                continue;
            }

            foreach ($transactionColumns as $transactionColumn) {
                if ($payment->{$transactionColumn} !== null) {
                    $cleared[$transactionColumn] = null;
                }
            }
        }

        return $cleared;
    }

    /**
     * A closed Kurv link cannot be paid again (spec 0010, AC-6). When an edit changes the amount
     * or currency of such a payment, the saved link goes so the client gets a fresh one.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, null>
     */
    private function clearClosedKurvLink(Payment $payment, array $data): array
    {
        if ($payment->provider !== PaymentProvider::Kurv || $payment->kurv_link_closed_at === null) {
            return [];
        }

        if ((int) ($data['amount'] ?? $payment->amount) === (int) $payment->amount
            && ($data['currency'] ?? $payment->currency) === $payment->currency) {
            return [];
        }

        return [
            'kurv_request_id' => null, 'kurv_payment_url' => null, 'kurv_payment_id' => null,
            'kurv_charge_started_at' => null, 'kurv_last_lookup_at' => null, 'kurv_link_closed_at' => null,
        ];
    }

    public function destroy(Payment $payment): RedirectResponse
    {
        Gate::authorize('delete', $payment);

        // A Worldpay payment that has a hosted page can no longer be removed, for good (spec 0014, AC-7).
        if ($payment->provider === PaymentProvider::Worldpay && $payment->worldpay_charge_started_at !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has a Worldpay payment page and cannot be deleted.']);

            return redirect()->back();
        }

        // A Square payment with a charge attempt may already have moved money and cannot be deleted.
        if ($payment->provider === PaymentProvider::Square && $payment->square_charge_started_at !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has a Square charge attempt and cannot be deleted.']);

            return redirect()->back();
        }

        // A Dodo session that may still be paid, or a payment in flight on it, blocks deletion. A session past its
        // expiry is read once (read only); if that read fails the payment stays (spec 0017, AC-8).
        // The check and the delete run under the checkout lock, so a session cannot be made in between.
        if ($payment->provider === PaymentProvider::Dodo && $payment->status === 'pending') {
            $lock = Cache::lock('dodo:checkout:'.$payment->id, (int) config('services.dodo.lock_seconds', 60));

            if (! $lock->get()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment is being prepared for checkout. Try again in a moment.']);

                return redirect()->back();
            }

            try {
                $payment->refresh()->loadMissing('dodoAccount');

                if ($payment->dodo_session_id !== null && app(DodoSessionGuard::class)->check($payment) !== DodoSessionGuard::FREE) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has a Dodo checkout that may still be paid and cannot be deleted.']);

                    return redirect()->back();
                }

                $payment->delete();
            } finally {
                $lock->release();
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment deleted.']);

            return redirect()->route('payments.index');
        }

        // Paddle (spec 0019, AC-8): the Paddle transaction is cancelled first, and the delete goes ahead only if Paddle
        // accepts. A paid or completed transaction, or a failed call, refuses it. The check and the delete run under
        // the checkout lock, so a transaction cannot be made in between.
        if ($payment->provider === PaymentProvider::Paddle && $payment->status === 'pending') {
            $lock = Cache::lock('paddle:checkout:'.$payment->id, (int) config('services.paddle.lock_seconds', 45));

            if (! $lock->get()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment is being prepared for checkout. Try again in a moment.']);

                return redirect()->back();
            }

            try {
                $payment->refresh()->loadMissing('paddleAccount');

                $result = app(PaddleTransactionCanceller::class)->cancel($payment);

                if ($result !== PaddleTransactionCanceller::CANCELLED) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => $result === PaddleTransactionCanceller::CONFIRMING
                        ? 'This payment is being confirmed by Paddle and cannot be deleted.'
                        : 'Paddle could not be reached to cancel this payment, so it was not deleted. Try again.']);

                    return redirect()->back();
                }

                $payment->delete();
            } finally {
                $lock->release();
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment deleted.']);

            return redirect()->route('payments.index');
        }

        // Ziina (spec 0024, AC-10): a link that is not closed may still be paid. Checked under the checkout lock.
        if ($payment->provider === PaymentProvider::Ziina) {
            $lock = Cache::lock('ziina:checkout:'.$payment->id, (int) config('services.ziina.lock_seconds', 60));

            if (! $lock->get()) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment is being prepared for checkout. Try again in a moment.']);

                return redirect()->back();
            }

            try {
                if ($payment->refresh()->hasOpenZiinaLink()) {
                    Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has a Ziina link that may still be paid and cannot be deleted.']);

                    return redirect()->back();
                }

                $payment->delete();
            } finally {
                $lock->release();
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment deleted.']);

            return redirect()->route('payments.index');
        }

        // A payment NMI may already have charged cannot be removed (spec 0012, AC-13).
        if ($payment->provider === PaymentProvider::Nmi && $payment->nmi_first_attempt_at !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has been tried at NMI and cannot be deleted.']);

            return redirect()->back();
        }

        // A Kurv link that Kurv has not reported closed can still be paid, so it blocks deletion (spec 0010, AC-6).
        if ($payment->provider === PaymentProvider::Kurv && $payment->kurv_charge_started_at !== null && $payment->kurv_link_closed_at === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has an open Kurv payment link and cannot be deleted.']);

            return redirect()->back();
        }

        // An open Whop checkout would stay payable, so a payment with one cannot be removed (spec 0009, AC-6).
        if ($payment->provider === PaymentProvider::Whop && $payment->whop_checkout_configuration_id !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'This payment has an open Whop checkout and cannot be deleted.']);

            return redirect()->back();
        }

        $payment->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment deleted.']);

        return redirect()->route('payments.index');
    }

    public function resetLock(Payment $payment, CardLockGuard $guard): RedirectResponse
    {
        Gate::authorize('resetLock', $payment);

        $guard->reset($payment);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Card lock released. The customer can try again.']);

        return back();
    }

    public function show(Payment $payment): Response
    {
        Gate::authorize('view', $payment);
        $payment->loadMissing(['brand', 'stripeAccount', 'revolutAccount', 'squareAccount', 'vivaAccount', 'cloverAccount', 'mpgsAccount', 'authorizenetAccount', 'whopAccount', 'kurvAccount', 'nmiAccount', 'worldpayAccount', 'dodoAccount', 'paddleAccount', 'ziinaAccount', 'ziinaIntents', 'relationshipManager']);

        $user = auth()->user();
        $canViewStripeAccount = $user->hasRole('admin') || $user->hasRole('account');

        return Inertia::render('payments/Show', [
            'isAdmin' => $user->hasRole('admin'),
            'canCreate' => $user->can('create', Payment::class),
            'canViewStripeAccount' => $canViewStripeAccount,
            'attempts' => $user->hasRole('admin') ? $this->attemptHistory($payment) : null,
            'attemptLog' => $this->attemptLog($payment, $user),
            'frameEvents' => $this->dodoFrameEvents($payment, $user) ?? $this->paddleFrameEvents($payment, $user),
            'payment' => [
                'uuid' => $payment->uuid,
                'short_code' => $payment->short_code,
                'reference_code' => $payment->formattedReferenceCode(),
                'reference_slug' => $payment->urlReference(),
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'provider' => $payment->provider->value,
                'provider_label' => $payment->provider->label(),
                'client_name' => $payment->client_name,
                'client_email' => $payment->client_email,
                'country_name' => Countries::name($payment->country),
                'service' => $payment->service,
                'package' => $payment->package,
                'note' => $payment->note,
                'brand_name' => $payment->brand->name,
                'account_name' => $canViewStripeAccount ? $payment->providerAccountName() : null,
                'relationship_manager_name' => $payment->relationshipManager?->name,
                'created_at' => $payment->created_at->toISOString(),
                'card_locked_until' => $user->hasRole('admin') && $payment->isCardLocked() ? $payment->card_locked_until->toIso8601String() : null,
                'provider_reference' => match ($payment->provider) {
                    PaymentProvider::Stripe => $payment->stripe_payment_intent_id,
                    PaymentProvider::Revolut => $payment->revolut_order_id,
                    PaymentProvider::Square => $payment->square_payment_id,
                    PaymentProvider::Viva => $payment->viva_transaction_id ?? $payment->viva_order_code,
                    PaymentProvider::Clover => $payment->clover_payment_id,
                    PaymentProvider::Mpgs => $payment->mpgs_order_id,
                    PaymentProvider::Authorizenet => $payment->authorizenet_transaction_id,
                    PaymentProvider::Whop => $payment->whop_payment_id,
                    PaymentProvider::Kurv => $payment->kurv_payment_id ?? $payment->kurv_request_id,
                    PaymentProvider::Nmi => $payment->nmi_transaction_id ?? $payment->nmi_order_id,
                    PaymentProvider::Worldpay => $payment->worldpay_payment_id ?? $payment->worldpayPages()->orderByDesc('sequence')->value('transaction_reference'),
                    PaymentProvider::Dodo => $payment->dodo_payment_id ?? $payment->dodo_session_id,
                    PaymentProvider::Paddle => $payment->paddle_transaction_id,
                    PaymentProvider::Ziina => $payment->currentZiinaIntent()?->intent_id,
                },
                'is_test' => $payment->currentZiinaIntent()?->is_test ?? false,
                'paid_at' => $payment->paid_at?->toISOString(),
                'expires_at' => $payment->expires_at?->toISOString(),
                'proof_url' => $payment->proof_path ? route('payments.proof', $payment->uuid, false) : null,
                'proof_uploaded_at' => $payment->proof_uploaded_at?->toISOString(),
            ],
        ]);
    }

    /** Frame stall reports from the Paddle pay page (spec 0019, AC-15), admin only. */
    private function paddleFrameEvents(Payment $payment, $user): ?array
    {
        if (! $user->hasRole('admin') || $payment->provider !== PaymentProvider::Paddle) {
            return null;
        }

        return $payment->paddlePageEvents()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'event' => $e->event,
                'code' => $e->code,
                'message' => $e->detail,
                'client_info' => $e->client_info,
                'created_at' => $e->created_at?->toISOString(),
            ])
            ->all();
    }

    /** Frame stall reports from the Dodo embed pay page (spec 0018, AC-10), admin only. */
    private function dodoFrameEvents(Payment $payment, $user): ?array
    {
        if (! $user->hasRole('admin') || $payment->provider !== PaymentProvider::Dodo) {
            return null;
        }

        return $payment->dodoPageEvents()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'event' => $e->event,
                'code' => $e->code,
                'message' => $e->message,
                'client_info' => $e->client_info,
                'created_at' => $e->created_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * Shared attempt log (spec 0016), admin only. Null for everyone else and for any provider
     * with no extractor (the legacy providers keep their own card).
     *
     * @return array{provider: string, rows: list<array<string, mixed>>}|null
     */
    private function attemptLog(Payment $payment, $user): ?array
    {
        if (! $user->hasRole('admin') || ! array_key_exists($payment->provider->value, config('payment_attempts.extractors', []))) {
            return null;
        }

        return [
            'provider' => $payment->provider->value,
            'rows' => $payment->paymentAttempts()
                ->orderByDesc('sequence')
                ->limit((int) config('payment_attempts.limits.page_rows', 100))
                ->get()
                ->map(fn (PaymentAttempt $a) => [
                    'id' => $a->id,
                    'sequence' => $a->sequence,
                    'event' => $a->event,
                    'status' => $a->status,
                    'amount' => $a->amount,
                    'currency' => $a->currency,
                    'amount_reported' => $a->amount_reported,
                    'reference' => $a->reference,
                    'error_code' => $a->error_code,
                    'reason' => $a->reason,
                    'source' => $a->source,
                    'request' => $a->request,
                    'response' => $a->response,
                    'occurred_at' => $a->occurred_at->toISOString(),
                ])
                ->all(),
        ];
    }

    /**
     * Attempt history for the admin-only "Payment attempts" card. MPGS and Authorize.net
     * keep one row per attempt (`reference` is the order id or the transaction id).
     * Authorize.net payments made before attempts were stored have no rows, so they also
     * carry the first/latest attempt summary. Other providers have no attempt history.
     *
     * @return array{provider: string, rows: list<array<string, mixed>>, summary?: array<string, mixed>}|null
     */
    private function attemptHistory(Payment $payment): ?array
    {
        return match ($payment->provider) {
            PaymentProvider::Mpgs => [
                'provider' => 'mpgs',
                'rows' => $payment->mpgsChargeAttempts()
                    ->orderByDesc('sequence')
                    ->get()
                    ->map(fn ($attempt) => [
                        'sequence' => $attempt->sequence,
                        'reference' => $attempt->order_id,
                        'status' => $attempt->status,
                        'reason' => $attempt->decline_reason,
                        'started_at' => $attempt->created_at->toISOString(),
                    ])
                    ->all(),
            ],
            PaymentProvider::Authorizenet => [
                'provider' => 'authorizenet',
                'rows' => $payment->authorizenetChargeAttempts()
                    ->orderByDesc('sequence')
                    ->get()
                    ->map(fn ($attempt) => [
                        'sequence' => $attempt->sequence,
                        'reference' => $attempt->transaction_id,
                        'status' => $attempt->status,
                        'reason' => $attempt->reason,
                        'started_at' => $attempt->created_at->toISOString(),
                    ])
                    ->all(),
                'summary' => [
                    'first_attempt_at' => $payment->authorizenet_first_attempt_at?->toISOString(),
                    'last_attempt_at' => $payment->authorizenet_last_attempt_at?->toISOString(),
                    'transaction_id' => $payment->authorizenet_transaction_id,
                    'status' => $payment->status,
                ],
            ],
            // NMI (spec 0012, AC-11): one row per charge call or 3DS failure, newest first.
            PaymentProvider::Nmi => [
                'provider' => 'nmi',
                'rows' => $payment->nmiChargeAttempts()
                    ->orderByDesc('sequence')
                    ->get()
                    ->map(fn ($attempt) => [
                        'sequence' => $attempt->sequence,
                        'reference' => $attempt->transaction_id,
                        'status' => $attempt->status,
                        'reason' => $attempt->reason,
                        'client_info' => $attempt->client_info,
                        'started_at' => $attempt->created_at->toISOString(),
                    ])
                    ->all(),
                'summary' => [
                    'first_attempt_at' => $payment->nmi_first_attempt_at?->toISOString(),
                    'last_attempt_at' => $payment->nmi_last_attempt_at?->toISOString(),
                    'transaction_id' => $payment->nmi_transaction_id,
                    'status' => $payment->status,
                ],
            ],
            // Kurv (spec 0010, AC-11): one row per lookup, newest first, with where it came from.
            PaymentProvider::Kurv => [
                'provider' => 'kurv',
                'rows' => $payment->kurvLookupAttempts()
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(100)
                    ->get()
                    ->map(fn ($attempt) => [
                        'sequence' => $attempt->id,
                        'reference' => $attempt->kurv_request_id,
                        'status' => $attempt->outcome,
                        'status_detail' => collect([$attempt->kurv_status, $attempt->result_code])->filter()->implode(' · ') ?: null,
                        'reason' => $attempt->reason,
                        'source' => $attempt->source,
                        'started_at' => $attempt->created_at->toISOString(),
                    ])
                    ->all(),
                'summary' => [
                    'kurv_request_id' => $payment->kurv_request_id,
                    'kurv_payment_id' => $payment->kurv_payment_id,
                    'charge_started_at' => $payment->kurv_charge_started_at?->toISOString(),
                ],
            ],
            // Worldpay (spec 0014, AC-9; spec 0015, AC-11): one row per lookup (hosted page or card attempt) and one
            // row per card charge, newest first, with where it came from. Page report rows show here only.
            PaymentProvider::Worldpay => $this->worldpayAttemptHistory($payment),
            default => null,
        };
    }

    /**
     * @return array{provider: string, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function worldpayAttemptHistory(Payment $payment): array
    {
        $lookups = $payment->worldpayLookupAttempts()
            ->with(['page:id,transaction_reference', 'chargeAttempt:id,transaction_reference'])
            ->orderByDesc('last_checked_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($attempt) => [
                'sequence' => $attempt->id,
                'reference' => $attempt->page?->transaction_reference ?? $attempt->chargeAttempt?->transaction_reference,
                'status' => $attempt->outcome,
                'status_detail' => $attempt->last_event,
                'reason' => $attempt->reason,
                'source' => $attempt->source,
                'started_at' => ($attempt->last_checked_at ?? $attempt->created_at)?->toISOString(),
            ]);

        // Card charge rows hold only what PayHub wrote: never a card value, session, token or link.
        $charges = $payment->worldpayChargeAttempts()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (WorldpayChargeAttempt $attempt) => [
                'sequence' => $attempt->id,
                'reference' => $attempt->transaction_reference,
                'status' => $attempt->outcome,
                'status_detail' => collect([$attempt->step, $attempt->method, $attempt->last_event, $attempt->response_code])->filter()->implode(' · ') ?: null,
                'reason' => $attempt->reason,
                'client_info' => $attempt->client_info,
                'source' => 'charge',
                'started_at' => $attempt->created_at->toISOString(),
            ]);

        // Where Worldpay sent the client back (failure, error, cancel, expiry), with the error reference and text
        // from the address. Display only, never a status.
        $returns = $payment->worldpayPageReturns()
            ->with('page:id,transaction_reference')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($return) => [
                'sequence' => $return->id,
                'reference' => $return->page?->transaction_reference,
                'status' => 'returned',
                'status_detail' => collect([$return->word, $return->error_ref])->filter()->implode(' · '),
                // A failed or errored return with a reference but no text: Worldpay gave no reason (a failed 3DS code does this).
                'reason' => $return->error_text
                    ?? (in_array($return->word, ['failure', 'error'], true) && $return->error_ref !== null
                        ? 'Worldpay gave no reason. Give this reference to Worldpay support.'
                        : null),
                'source' => 'client return',
                'started_at' => $return->created_at?->toISOString(),
            ]);

        $stuckHours = (int) config('services.worldpay.card_stuck_hours', 24);

        return [
            'provider' => 'worldpay',
            'rows' => $lookups->concat($charges)->concat($returns)->sortByDesc('started_at')->values()->all(),
            'summary' => [
                'worldpay_payment_id' => $payment->worldpay_payment_id,
                'page_count' => $payment->worldpayPages()->count(),
                'charge_attempt_count' => $payment->worldpayChargeAttempts()->real()->count(),
                'charge_started_at' => $payment->worldpay_charge_started_at?->toISOString(),
                // Two charges were found for this payment (spec 0015, AC-9).
                'has_duplicate' => $payment->worldpayLookupAttempts()->where('outcome', 'duplicate')->exists(),
                // A charge Worldpay has not settled after the limit (spec 0015, AC-8).
                'has_unsettled_charge' => $payment->status === 'pending'
                    && $payment->worldpayChargeAttempts()->where('outcome', 'approved')
                        ->where('created_at', '<=', now()->subHours($stuckHours))->exists(),
            ],
        ];
    }
}
