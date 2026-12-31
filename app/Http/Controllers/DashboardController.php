<?php

namespace App\Http\Controllers;

use App\Services\DashboardMetrics;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Render the payments analytics dashboard (admin + account only).
     */
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'brand_id' => ['nullable', 'integer'],
            'relationship_manager_id' => ['nullable', 'integer'],
            'provider' => ['nullable', 'in:stripe,revolut,square,viva,clover,mpgs,authorizenet,whop,kurv,nmi,worldpay,dodo,paddle,ziina'],
            'account' => ['nullable', 'string'],
            'currency' => ['nullable', 'in:usd,gbp,pkr'],
        ]);

        $filters['received'] = $request->boolean('received');

        // No dates given: show the current month so far. The page also gets this range
        // so "Clear" can return to it, and Accounts Today stays on "today" for it.
        $defaultRange = [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
        ];

        if (empty($filters['from']) && empty($filters['to'])) {
            $filters['from'] = $defaultRange['from'];
            $filters['to'] = $defaultRange['to'];
            $filters['range_defaulted'] = true;
        }

        $props = DashboardMetrics::for($filters);
        $props['defaultRange'] = $defaultRange;

        if ($request->user()->hasRole('admin')) {
            $props['lockedPayments'] = DashboardMetrics::lockedPayments();
        }

        return Inertia::render('Dashboard', $props);
    }
}
