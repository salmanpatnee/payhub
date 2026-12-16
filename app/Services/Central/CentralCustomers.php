<?php

namespace App\Services\Central;

use App\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one rule for who is a customer inside a window (contract v1).
 *
 * A customer is the trimmed, lowercased client email (there is no customer id)
 * with a completed payment paid inside the window, counted once. New = the first
 * ever completed payment is inside the window; existing = it was before. The
 * summary badge and the customer list both read through this class so they
 * cannot disagree.
 */
class CentralCustomers
{
    /**
     * @return array{new: int, existing: int}
     */
    public function counts(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        [$start] = $this->bounds($from, $to);

        $totals = $this->base($from, $to);

        $row = $start === null
            ? $totals->selectRaw('count(*) as total, count(*) as new_count')->first()
            : $totals->selectRaw('count(*) as total, sum(case when first_paid >= ? then 1 else 0 end) as new_count', [$start])->first();

        $total = (int) ($row->total ?? 0);
        $new = (int) ($row->new_count ?? 0);

        return ['new' => $new, 'existing' => $total - $new];
    }

    /**
     * One page of customers behind the summary badge. Same base rule as counts().
     *
     * @param  'new'|'existing'|'all'  $type
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function list(?CarbonImmutable $from, ?CarbonImmutable $to, string $type, ?string $search, int $page, int $perPage): array
    {
        [$start, $end] = $this->bounds($from, $to);

        [$insideSql, $insideBindings] = $this->inside($start, $end);

        $select = ['min(paid_at) as first_paid'];
        $bindings = [];

        $select[] = 'lower(trim(client_email)) as email';

        $select[] = "sum(case when {$insideSql} then 1 else 0 end) as payments_count";
        array_push($bindings, ...$insideBindings);

        foreach (config('central.currencies') as $currency) {
            $select[] = "sum(case when {$insideSql} and lower(currency) = ? then amount else 0 end) as paid_{$currency}";
            array_push($bindings, ...[...$insideBindings, $currency]);
        }

        $select[] = "max(case when {$insideSql} then paid_at end) as last_paid";
        array_push($bindings, ...$insideBindings);

        $perCustomer = Payment::query()
            ->where('status', 'completed')
            ->whereNotNull('paid_at')
            ->whereRaw("trim(coalesce(client_email, '')) <> ''")
            ->selectRaw(implode(', ', $select), $bindings)
            ->groupByRaw('lower(trim(client_email))')
            ->havingRaw('sum(case when '.$insideSql.' then 1 else 0 end) > 0', $insideBindings);

        // Latest completed payment's name over all time (the customer's current name): the
        // payment with no later completed payment for the same email. A join, not a column
        // inside the grouped query, so strict group by modes stay happy.
        $latestNames = DB::table('payments as p2')
            ->whereNull('p2.deleted_at')
            ->where('p2.status', 'completed')
            ->whereNotNull('p2.paid_at')
            ->whereRaw("trim(coalesce(p2.client_email, '')) <> ''")
            ->whereRaw("not exists (select 1 from payments p3 where p3.deleted_at is null and p3.status = 'completed' and p3.paid_at is not null and lower(trim(p3.client_email)) = lower(trim(p2.client_email)) and (p3.paid_at > p2.paid_at or (p3.paid_at = p2.paid_at and p3.id > p2.id)))")
            ->selectRaw('lower(trim(p2.client_email)) as name_email, p2.client_name as latest_name');

        $query = DB::query()
            ->fromSub($perCustomer, 'customers')
            ->leftJoinSub($latestNames, 'names', 'names.name_email', '=', 'customers.email')
            ->select('customers.*', 'names.latest_name');

        // type and search narrow the list; they never change who is new (first_paid decides).
        if ($type === 'new') {
            if ($start !== null) {
                $query->where('customers.first_paid', '>=', $start);
            }
        } elseif ($type === 'existing') {
            $start === null ? $query->whereRaw('1 = 0') : $query->where('customers.first_paid', '<', $start);
        }

        if ($search !== null && $search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(fn (Builder $q) => $q
                ->whereRaw("lower(customers.email) like ? escape '!'", [$like])
                ->orWhereRaw("lower(coalesce(names.latest_name, '')) like ? escape '!'", [$like]));
        }

        $total = (clone $query)->count();

        $rows = $query
            ->orderByDesc('customers.last_paid')
            ->orderBy('customers.email')
            ->forPage($page, $perPage)
            ->get()
            ->map(fn (object $row): array => [
                'email' => $row->email,
                'name' => $row->latest_name !== null && $row->latest_name !== '' ? $row->latest_name : null,
                'is_new' => $start === null || $row->first_paid >= $start,
                'payments_count' => (int) $row->payments_count,
                'paid' => $this->paidPerCurrency($row),
                'last_paid_at' => $this->iso($row->last_paid),
            ])
            ->all();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * @return array<string, int>
     */
    private function paidPerCurrency(object $row): array
    {
        $paid = [];
        foreach (config('central.currencies') as $currency) {
            $paid[$currency] = (int) ($row->{'paid_'.$currency} ?? 0);
        }

        return $paid;
    }

    private function iso(?string $appTimeValue): ?string
    {
        return $appTimeValue === null ? null : CarbonImmutable::parse($appTimeValue, config('app.timezone'))
            ->setTimezone((string) config('central.timezone'))
            ->toIso8601String();
    }

    /**
     * SQL fragment and bindings for "paid inside the window".
     *
     * @return array{0: string, 1: list<string>}
     */
    private function inside(?string $start, ?string $end): array
    {
        $inside = ['paid_at is not null'];
        $bindings = [];
        if ($start !== null) {
            $inside[] = 'paid_at >= ?';
            $bindings[] = $start;
        }
        if ($end !== null) {
            $inside[] = 'paid_at < ?';
            $bindings[] = $end;
        }

        return [implode(' and ', $inside), $bindings];
    }

    /**
     * One row per customer with a completed payment inside the window, with
     * their first ever paid time as `first_paid`.
     */
    private function base(?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        [$start, $end] = $this->bounds($from, $to);
        [$insideSql, $bindings] = $this->inside($start, $end);

        $perCustomer = Payment::query()
            ->where('status', 'completed')
            ->whereNotNull('paid_at')
            ->whereRaw("trim(coalesce(client_email, '')) <> ''")
            ->selectRaw('min(paid_at) as first_paid')
            ->groupByRaw('lower(trim(client_email))')
            ->havingRaw('sum(case when '.$insideSql.' then 1 else 0 end) > 0', $bindings);

        return DB::query()->fromSub($perCustomer, 'customers');
    }

    /**
     * Window edges as app timezone strings.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function bounds(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $format = 'Y-m-d H:i:s';
        $appTimezone = config('app.timezone');

        return [
            $from?->setTimezone($appTimezone)->format($format),
            $to?->setTimezone($appTimezone)->format($format),
        ];
    }
}
