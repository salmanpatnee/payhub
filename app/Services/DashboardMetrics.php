<?php

namespace App\Services;

use App\Enums\PaymentProvider;
use App\Models\AuthorizenetAccount;
use App\Models\Brand;
use App\Models\CloverAccount;
use App\Models\DodoAccount;
use App\Models\PaddleAccount;
use App\Models\KurvAccount;
use App\Models\ZiinaAccount;
use App\Models\MpgsAccount;
use App\Models\NmiAccount;
use App\Models\WorldpayAccount;
use App\Models\Payment;
use App\Models\RelationshipManager;
use App\Models\RevolutAccount;
use App\Models\SquareAccount;
use App\Models\StripeAccount;
use App\Models\User;
use App\Models\VivaAccount;
use App\Models\WhopAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Computes aggregated analytics for the payments dashboard.
 *
 * All money is kept as integer cents and never summed across currencies —
 * USD and GBP are reported on separate keys. Formatting happens on the client.
 *
 * @phpstan-type Filters array{from?: string|null, to?: string|null, brand_id?: int|string|null, relationship_manager_id?: int|string|null, provider?: string|null, account?: string|null, currency?: string|null, received?: bool|null, range_defaulted?: bool|null}
 */
class DashboardMetrics
{
    private const COMPLETED = 'completed';

    private const PENDING = 'pending';

    private const FAILED = 'failed';

    private const CANCELLED = 'cancelled';

    /**
     * @param  Filters  $filters
     */
    public function __construct(private array $filters = []) {}

    /**
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    public static function for(array $filters): array
    {
        return (new self($filters))->build();
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return [
            'kpis' => $this->kpis(),
            'revenueTrend' => $this->revenueTrend(),
            'funnel' => $this->funnel(),
            'brandPerformance' => $this->brandPerformance(),
            'userLeaderboard' => $this->userLeaderboard(),
            'currencySplit' => $this->currencySplit(),
            'accountsToday' => $this->accountsToday(),
            'worklist' => $this->worklist(),
            'insights' => $this->insights(),
            'filters' => $this->resolvedFilters(),
            'filterOptions' => $this->filterOptions(),
        ];
    }

    /**
     * Non-date filters applied (status excluded — callers add it).
     */
    private function filteredQuery(): Builder
    {
        [$accountProvider, $accountId] = $this->parsedAccountFilter();

        return Payment::query()
            ->when($this->filters['brand_id'] ?? null, fn ($q, $v) => $q->where('brand_id', $v))
            ->when($this->filters['relationship_manager_id'] ?? null, fn ($q, $v) => $q->where('relationship_manager_id', $v))
            ->when($this->filters['provider'] ?? null, fn ($q, $v) => $q->where('provider', $v))
            ->when($accountProvider === 'stripe', fn ($q) => $q->where('stripe_account_id', $accountId))
            ->when($accountProvider === 'revolut', fn ($q) => $q->where('revolut_account_id', $accountId))
            ->when($accountProvider === 'square', fn ($q) => $q->where('square_account_id', $accountId))
            ->when($accountProvider === 'viva', fn ($q) => $q->where('viva_account_id', $accountId))
            ->when($accountProvider === 'clover', fn ($q) => $q->where('clover_account_id', $accountId))
            ->when($accountProvider === 'mpgs', fn ($q) => $q->where('mpgs_account_id', $accountId))
            ->when($accountProvider === 'authorizenet', fn ($q) => $q->where('authorizenet_account_id', $accountId))
            ->when($accountProvider === 'whop', fn ($q) => $q->where('whop_account_id', $accountId))
            ->when($accountProvider === 'kurv', fn ($q) => $q->where('kurv_account_id', $accountId))
            ->when($accountProvider === 'nmi', fn ($q) => $q->where('nmi_account_id', $accountId))
            ->when($accountProvider === 'worldpay', fn ($q) => $q->where('worldpay_account_id', $accountId))
            ->when($accountProvider === 'dodo', fn ($q) => $q->where('dodo_account_id', $accountId))
            ->when($accountProvider === 'paddle', fn ($q) => $q->where('paddle_account_id', $accountId))
            ->when($accountProvider === 'ziina', fn ($q) => $q->where('ziina_account_id', $accountId))
            ->when($this->filters['currency'] ?? null, fn ($q, $v) => $q->where('currency', $v));
    }

    /**
     * filteredQuery() plus the created_at date-range filter (status excluded — callers add it).
     */
    private function baseQuery(): Builder
    {
        return $this->filteredQuery()
            ->when($this->filters['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($this->filters['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v));
    }

    /**
     * Completed payments only. With the "received" switch on and a date range set, the range
     * applies to the day the money was paid (created day when paid_at is empty); otherwise
     * it is exactly baseQuery() plus the completed status.
     */
    private function completedQuery(): Builder
    {
        $from = $this->filters['from'] ?? null;
        $to = $this->filters['to'] ?? null;

        if (! $this->receivedMode() || (! $from && ! $to)) {
            return $this->baseQuery()->where('status', self::COMPLETED);
        }

        return $this->filteredQuery()
            ->where('status', self::COMPLETED)
            ->when($from, fn ($q, $v) => $q->whereRaw('DATE(COALESCE(paid_at, created_at)) >= ?', [$v]))
            ->when($to, fn ($q, $v) => $q->whereRaw('DATE(COALESCE(paid_at, created_at)) <= ?', [$v]));
    }

    private function receivedMode(): bool
    {
        return (bool) ($this->filters['received'] ?? false);
    }

    /**
     * Split the combined "{provider}:{id}" account filter into [provider, id].
     * Returns [null, null] when no (or a malformed) account filter is set.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function parsedAccountFilter(): array
    {
        $value = $this->filters['account'] ?? null;

        if (! is_string($value) || ! str_contains($value, ':')) {
            return [null, null];
        }

        [$provider, $id] = explode(':', $value, 2);

        return in_array($provider, ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo', 'paddle', 'ziina'], true) && ctype_digit($id)
            ? [$provider, (int) $id]
            : [null, null];
    }

    /**
     * @return array<string, mixed>
     */
    private function kpis(): array
    {
        $counts = (clone $this->baseQuery())
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $completedCount = (int) ($counts[self::COMPLETED] ?? 0);
        $failedCount = (int) ($counts[self::FAILED] ?? 0);
        $totalCount = (int) $counts->sum();

        $collected = $this->revenueByCurrency(self::COMPLETED);
        $pending = $this->revenueByCurrency(self::PENDING);

        $avgByCurrency = (clone $this->completedQuery())
            ->selectRaw('currency, avg(amount) as a')
            ->groupBy('currency')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->currency => (int) round((float) $r->a)])
            ->all();

        $activeBrands = (clone $this->completedQuery())
            ->distinct()
            ->count('brand_id');

        return [
            'collected' => $collected,
            'conversionRate' => $totalCount > 0 ? round($completedCount / $totalCount * 100, 1) : 0.0,
            'pendingPipeline' => [
                'amounts' => $pending,
                'count' => (int) ($counts[self::PENDING] ?? 0),
            ],
            'successRate' => ($completedCount + $failedCount) > 0
                ? round($completedCount / ($completedCount + $failedCount) * 100, 1)
                : 0.0,
            'avgPaymentValue' => $avgByCurrency,
            'activeBrands' => $activeBrands,
            'completedCount' => $completedCount,
            'totalCount' => $totalCount,
        ];
    }

    /**
     * Completed-revenue cents keyed by currency, e.g. ['usd' => 1411600, 'gbp' => 23000].
     *
     * @return array<string, int>
     */
    private function revenueByCurrency(string $status): array
    {
        $query = $status === self::COMPLETED
            ? $this->completedQuery()
            : $this->baseQuery()->where('status', $status);

        return (clone $query)
            ->selectRaw('currency, sum(amount) as s')
            ->groupBy('currency')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->currency => (int) $r->s])
            ->all();
    }

    /**
     * Daily completed revenue per currency, based on paid_at (not created_at —
     * a payment created within range can still pay outside it, and vice versa).
     *
     * @return array<int, array{date: string, currency: string, total: int}>
     */
    private function revenueTrend(): array
    {
        return (clone $this->filteredQuery())
            ->where('status', self::COMPLETED)
            ->whereNotNull('paid_at')
            ->when($this->filters['from'] ?? null, fn ($q, $v) => $q->whereDate('paid_at', '>=', $v))
            ->when($this->filters['to'] ?? null, fn ($q, $v) => $q->whereDate('paid_at', '<=', $v))
            ->selectRaw('DATE(paid_at) as d, currency, sum(amount) as s')
            ->groupBy('d', 'currency')
            ->orderBy('d')
            ->get()
            ->map(fn ($r) => [
                'date' => (string) $r->d,
                'currency' => (string) $r->currency,
                'total' => (int) $r->s,
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function funnel(): array
    {
        $counts = (clone $this->baseQuery())
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $now = Carbon::now();
        $expired = (clone $this->baseQuery())
            ->where('status', self::PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->count();

        return [
            'total' => (int) $counts->sum(),
            'pending' => (int) ($counts[self::PENDING] ?? 0),
            'completed' => (int) ($counts[self::COMPLETED] ?? 0),
            'failed' => (int) ($counts[self::FAILED] ?? 0),
            'cancelled' => (int) ($counts[self::CANCELLED] ?? 0),
            'expired' => $expired,
        ];
    }

    /**
     * Per-brand performance: completed revenue (per currency), counts, conversion.
     *
     * @return array<int, array<string, mixed>>
     */
    private function brandPerformance(): array
    {
        $names = Brand::query()->pluck('name', 'id');

        return $this->groupedPerformance('brand_id')
            ->map(function (array $row) use ($names) {
                $row['name'] = $names[$row['id']] ?? "Brand #{$row['id']}";

                return $row;
            })
            ->sortByDesc(fn (array $r) => $this->primaryRevenue($r['revenue']))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function userLeaderboard(): array
    {
        $names = User::query()->pluck('name', 'id');

        return $this->groupedPerformance('user_id')
            ->map(function (array $row) use ($names) {
                $row['name'] = $row['id'] !== null
                    ? ($names[$row['id']] ?? "User #{$row['id']}")
                    : 'Unassigned';

                return $row;
            })
            ->sortByDesc(fn (array $r) => $this->primaryRevenue($r['revenue']))
            ->values()
            ->all();
    }

    /**
     * Shared group-by aggregation for brand/RM performance.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function groupedPerformance(string $column): Collection
    {
        $created = (clone $this->baseQuery())
            ->selectRaw("{$column} as gid, status, count(*) as c")
            ->groupBy('gid', 'status')
            ->get()
            ->groupBy(fn ($r) => (string) $r->gid);

        $paid = (clone $this->completedQuery())
            ->selectRaw("{$column} as gid, currency, count(*) as c, sum(amount) as s")
            ->groupBy('gid', 'currency')
            ->get()
            ->groupBy(fn ($r) => (string) $r->gid);

        return collect(array_unique([...$created->keys()->all(), ...$paid->keys()->all()]))
            ->map(function ($gid) use ($created, $paid) {
                $gid = (string) $gid;
                $total = 0;
                $createdCompleted = 0;

                foreach ($created->get($gid, []) as $r) {
                    $total += (int) $r->c;
                    if ($r->status === self::COMPLETED) {
                        $createdCompleted += (int) $r->c;
                    }
                }

                $revenue = [];
                $completed = 0;

                foreach ($paid->get($gid, []) as $r) {
                    $completed += (int) $r->c;
                    $revenue[$r->currency] = ($revenue[$r->currency] ?? 0) + (int) $r->s;
                }

                return [
                    'id' => $gid === '' ? null : (int) $gid,
                    'revenue' => $revenue,
                    'completedCount' => $completed,
                    'totalCount' => $total,
                    'conversionRate' => $total > 0 ? round($createdCompleted / $total * 100, 1) : null,
                ];
            })
            ->values();
    }

    /**
     * PKR is left out of the fallback: its nominal amounts are far larger than USD/GBP
     * and would win the ranking without being comparable.
     *
     * @param  array<string, int>  $revenue
     */
    private function primaryRevenue(array $revenue): int
    {
        $comparable = array_diff_key($revenue, ['pkr' => true]);

        return $comparable['usd'] ?? (array_sum($comparable) > 0 ? max($comparable) : 0);
    }

    /**
     * @return array<string, int>
     */
    private function currencySplit(): array
    {
        return $this->revenueByCurrency(self::COMPLETED);
    }

    /**
     * Per-account "right now" intake. Respects an explicit dashboard date
     * filter same as every other panel, but — unlike the rest of the
     * dashboard, which defaults to the current month — this panel's own
     * default (no dates picked, so `range_defaulted`) is "today", since it's
     * an operational, right-now view rather than a historical total.
     *
     * Accepted = completed payments paid within the range. Pending = pending
     * links created within the range (still live, may convert). Currencies
     * never merged.
     *
     * @return array<int, array{id: int, provider: string, name: string, accepted: array<string, int>, pending: array<string, int>}>
     */
    private function accountsToday(): array
    {
        $from = $this->filters['from'] ?? null;
        $to = $this->filters['to'] ?? null;

        if ((! $from && ! $to) || ($this->filters['range_defaulted'] ?? false)) {
            $from = $to = Carbon::today()->toDateString();
        }

        $accepted = $this->accountCurrencyTotals(
            (clone $this->filteredQuery())
                ->where('status', self::COMPLETED)
                ->whereNotNull('paid_at')
                ->when($from, fn ($q, $v) => $q->whereDate('paid_at', '>=', $v))
                ->when($to, fn ($q, $v) => $q->whereDate('paid_at', '<=', $v))
        );

        $pending = $this->accountCurrencyTotals(
            (clone $this->filteredQuery())
                ->where('status', self::PENDING)
                ->when($from, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
                ->when($to, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
        );

        $stripeNames = StripeAccount::query()->pluck('account_name', 'id');
        $revolutNames = RevolutAccount::query()->pluck('account_name', 'id');
        $squareNames = SquareAccount::query()->pluck('account_name', 'id');
        $vivaNames = VivaAccount::query()->pluck('account_name', 'id');
        $cloverNames = CloverAccount::query()->pluck('account_name', 'id');
        $mpgsNames = MpgsAccount::query()->pluck('account_name', 'id');
        $authorizenetNames = AuthorizenetAccount::query()->pluck('account_name', 'id');
        $whopNames = WhopAccount::query()->pluck('account_name', 'id');
        $kurvNames = KurvAccount::query()->pluck('account_name', 'id');
        $nmiNames = NmiAccount::query()->pluck('account_name', 'id');
        $worldpayNames = WorldpayAccount::query()->pluck('account_name', 'id');
        $dodoNames = DodoAccount::query()->pluck('account_name', 'id');
        $paddleNames = PaddleAccount::query()->pluck('account_name', 'id');
        $ziinaNames = ZiinaAccount::query()->pluck('account_name', 'id');

        return collect(array_keys($accepted + $pending))
            ->map(function (string $key) use ($accepted, $pending, $stripeNames, $revolutNames, $squareNames, $vivaNames, $cloverNames, $mpgsNames, $authorizenetNames, $whopNames, $kurvNames, $nmiNames, $worldpayNames, $dodoNames, $paddleNames, $ziinaNames) {
                [$provider, $id] = explode(':', $key);
                $id = (int) $id;
                $name = match ($provider) {
                    'revolut' => $revolutNames[$id] ?? "Account #{$id}",
                    'square' => $squareNames[$id] ?? "Account #{$id}",
                    'viva' => $vivaNames[$id] ?? "Account #{$id}",
                    'clover' => $cloverNames[$id] ?? "Account #{$id}",
                    'mpgs' => $mpgsNames[$id] ?? "Account #{$id}",
                    'authorizenet' => $authorizenetNames[$id] ?? "Account #{$id}",
                    'whop' => $whopNames[$id] ?? "Account #{$id}",
                    'kurv' => $kurvNames[$id] ?? "Account #{$id}",
                    'nmi' => $nmiNames[$id] ?? "Account #{$id}",
                    'worldpay' => $worldpayNames[$id] ?? "Account #{$id}",
                    'dodo' => $dodoNames[$id] ?? "Account #{$id}",
                    'paddle' => $paddleNames[$id] ?? "Account #{$id}",
                    'ziina' => $ziinaNames[$id] ?? "Account #{$id}",
                    default => $stripeNames[$id] ?? "Account #{$id}",
                };

                return [
                    'id' => $id,
                    'provider' => $provider,
                    'name' => $name,
                    'accepted' => $accepted[$key] ?? [],
                    'pending' => $pending[$key] ?? [],
                ];
            })
            ->sortByDesc(fn (array $row) => $this->primaryRevenue($row['accepted']) + $this->primaryRevenue($row['pending']))
            ->values()
            ->all();
    }

    /**
     * Reduce a grouped query to ["{provider}:{accountId}" => [currency => cents]].
     * The account id is resolved per provider; rows with no account are skipped.
     *
     * @return array<string, array<string, int>>
     */
    private function accountCurrencyTotals(Builder $query): array
    {
        $totals = [];

        $query->selectRaw('provider, stripe_account_id, revolut_account_id, square_account_id, viva_account_id, clover_account_id, mpgs_account_id, authorizenet_account_id, whop_account_id, kurv_account_id, nmi_account_id, worldpay_account_id, dodo_account_id, paddle_account_id, ziina_account_id, currency, sum(amount) as s')
            ->groupBy('provider', 'stripe_account_id', 'revolut_account_id', 'square_account_id', 'viva_account_id', 'clover_account_id', 'mpgs_account_id', 'authorizenet_account_id', 'whop_account_id', 'kurv_account_id', 'nmi_account_id', 'worldpay_account_id', 'dodo_account_id', 'paddle_account_id', 'ziina_account_id', 'currency')
            ->get()
            ->each(function ($r) use (&$totals) {
                $provider = $r->provider instanceof PaymentProvider ? $r->provider->value : (string) $r->provider;
                $id = match ($provider) {
                    'revolut' => $r->revolut_account_id,
                    'square' => $r->square_account_id,
                    'viva' => $r->viva_account_id,
                    'clover' => $r->clover_account_id,
                    'mpgs' => $r->mpgs_account_id,
                    'authorizenet' => $r->authorizenet_account_id,
                    'whop' => $r->whop_account_id,
                    'kurv' => $r->kurv_account_id,
                    'nmi' => $r->nmi_account_id,
                    'worldpay' => $r->worldpay_account_id,
                    'dodo' => $r->dodo_account_id,
                    'paddle' => $r->paddle_account_id,
                    'ziina' => $r->ziina_account_id,
                    default => $r->stripe_account_id,
                };

                if ($id === null) {
                    return;
                }

                $totals["{$provider}:".(int) $id][$r->currency] = (int) $r->s;
            });

        return $totals;
    }

    /**
     * Stale-pending links (recoverable money) and top high-value payments.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function worklist(): array
    {
        $stalePending = (clone $this->baseQuery())
            ->with(['brand', 'relationshipManager'])
            ->where('status', self::PENDING)
            ->orderByDesc('amount')
            ->limit(10)
            ->get()
            ->map(fn (Payment $p) => $this->paymentRow($p))
            ->all();

        $highValue = (clone $this->baseQuery())
            ->with(['brand', 'relationshipManager'])
            ->orderByDesc('amount')
            ->limit(10)
            ->get()
            ->map(fn (Payment $p) => $this->paymentRow($p))
            ->all();

        return [
            'stalePending' => $stalePending,
            'highValue' => $highValue,
        ];
    }

    /**
     * Payments whose pay page is paused by the card attempt lock right now (admin only,
     * ignores the dashboard filters so a locked payment is never hidden by one).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function lockedPayments(): array
    {
        $self = new self;

        return Payment::query()
            ->cardLocked()
            ->with(['brand', 'relationshipManager'])
            ->orderBy('card_locked_until')
            ->limit(50)
            ->get()
            ->map(fn (Payment $p) => $self->paymentRow($p) + [
                'provider' => $p->provider->value,
                'locked_until' => $p->card_locked_until?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentRow(Payment $p): array
    {
        return [
            'uuid' => $p->uuid,
            'reference_code' => $p->reference_code,
            'client_name' => $p->client_name,
            'brand_name' => $p->brand?->name,
            'rm_name' => $p->relationshipManager?->name,
            'package' => $p->package,
            'amount' => (int) $p->amount,
            'currency' => $p->currency,
            'status' => $p->status,
            'expires_at' => $p->expires_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }

    /**
     * Pre-computed plain-language insight sentences.
     *
     * @return array<int, string>
     */
    private function insights(): array
    {
        $insights = [];
        $kpis = $this->kpis();
        $brands = $this->brandPerformance();

        $collectedUsd = $kpis['collected']['usd'] ?? 0;
        $pendingUsd = $kpis['pendingPipeline']['amounts']['usd'] ?? 0;
        $pendingCount = $kpis['pendingPipeline']['count'];

        if ($pendingUsd > 0) {
            $compare = $pendingUsd > $collectedUsd ? 'larger than' : 'on top of';
            $insights[] = sprintf(
                '$%s in pending links (%d payments) is unconverted — %s the $%s already collected.',
                number_format($pendingUsd / 100),
                $pendingCount,
                $compare,
                number_format($collectedUsd / 100),
            );
        }

        $totalUsd = collect($brands)->sum(fn (array $b) => $b['revenue']['usd'] ?? 0);
        if ($totalUsd > 0 && ! empty($brands)) {
            $top = $brands[0];
            $share = round(($top['revenue']['usd'] ?? 0) / $totalUsd * 100);
            $insights[] = sprintf('%s drives %d%% of completed USD revenue.', $top['name'], $share);
        }

        $users = $this->userLeaderboard();
        $totalUserUsd = collect($users)->sum(fn (array $r) => $r['revenue']['usd'] ?? 0);
        if ($totalUserUsd > 0 && ! empty($users)) {
            $topUser = $users[0];
            $share = round(($topUser['revenue']['usd'] ?? 0) / $totalUserUsd * 100);
            $insights[] = sprintf('%s generated %d%% of completed USD revenue.', $topUser['name'], $share);
        }

        if ($kpis['totalCount'] > 0) {
            $insights[] = sprintf(
                'Conversion rate is %.1f%% — %d of %d links completed.',
                $kpis['conversionRate'],
                $kpis['completedCount'],
                $kpis['totalCount'],
            );
        }

        $insights[] = sprintf('Success rate of attempted payments is %.1f%%.', $kpis['successRate']);

        return $insights;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolvedFilters(): array
    {
        return [
            'from' => $this->filters['from'] ?? null,
            'to' => $this->filters['to'] ?? null,
            'brand_id' => $this->filters['brand_id'] ?? null,
            'relationship_manager_id' => $this->filters['relationship_manager_id'] ?? null,
            'provider' => $this->filters['provider'] ?? null,
            'account' => $this->filters['account'] ?? null,
            'currency' => $this->filters['currency'] ?? null,
            'received' => $this->receivedMode(),
            'range_defaulted' => (bool) ($this->filters['range_defaulted'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function filterOptions(): array
    {
        return [
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'relationshipManagers' => RelationshipManager::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $this->filters['relationship_manager_id'] ?? null))
                ->orderBy('name')
                ->get(['id', 'name']),
            'accounts' => $this->accountOptions(),
        ];
    }

    /**
     * Union of Stripe + Revolut accounts as { value, name, provider }, where
     * value is the provider-qualified "{provider}:{id}" used by the account
     * filter (ids collide across providers, so they must be namespaced).
     *
     * @return array<int, array{value: string, name: string, provider: string}>
     */
    private function accountOptions(): array
    {
        $stripe = StripeAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (StripeAccount $a) => [
                'value' => "stripe:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'stripe',
            ]);

        $revolut = RevolutAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (RevolutAccount $a) => [
                'value' => "revolut:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'revolut',
            ]);

        $square = SquareAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (SquareAccount $a) => [
                'value' => "square:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'square',
            ]);

        $viva = VivaAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (VivaAccount $a) => [
                'value' => "viva:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'viva',
            ]);

        $clover = CloverAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (CloverAccount $a) => [
                'value' => "clover:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'clover',
            ]);

        $mpgs = MpgsAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (MpgsAccount $a) => [
                'value' => "mpgs:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'mpgs',
            ]);

        $authorizenet = AuthorizenetAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (AuthorizenetAccount $a) => [
                'value' => "authorizenet:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'authorizenet',
            ]);

        $whop = WhopAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (WhopAccount $a) => [
                'value' => "whop:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'whop',
            ]);

        $kurv = KurvAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (KurvAccount $a) => [
                'value' => "kurv:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'kurv',
            ]);

        $nmi = NmiAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (NmiAccount $a) => [
                'value' => "nmi:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'nmi',
            ]);

        $worldpay = WorldpayAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (WorldpayAccount $a) => [
                'value' => "worldpay:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'worldpay',
            ]);

        $dodo = DodoAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (DodoAccount $a) => [
                'value' => "dodo:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'dodo',
            ]);

        $paddle = PaddleAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (PaddleAccount $a) => [
                'value' => "paddle:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'paddle',
            ]);

        $ziina = ZiinaAccount::query()->orderBy('account_name')->get(['id', 'account_name'])
            ->map(fn (ZiinaAccount $a) => [
                'value' => "ziina:{$a->id}",
                'name' => $a->account_name,
                'provider' => 'ziina',
            ]);

        return $stripe->concat($revolut)->concat($square)->concat($viva)->concat($clover)->concat($mpgs)->concat($authorizenet)->concat($whop)->concat($kurv)->concat($nmi)->concat($worldpay)->concat($dodo)->concat($paddle)->concat($ziina)->values()->all();
    }
}
