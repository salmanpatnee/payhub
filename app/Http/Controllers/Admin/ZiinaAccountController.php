<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreZiinaAccountRequest;
use App\Http\Requests\Admin\UpdateZiinaAccountRequest;
use App\Models\Payment;
use App\Models\ZiinaAccount;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ZiinaAccountController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/ziina-accounts/Index', [
            'ziinaAccounts' => ZiinaAccount::orderBy('account_name')
                ->get()
                ->map(fn (ZiinaAccount $account) => [
                    'id' => $account->id,
                    'account_name' => $account->account_name,
                    'prefix' => $account->prefix,
                    'is_test_mode' => $account->is_test_mode,
                    'is_active' => $account->is_active,
                    'has_webhook' => ! empty($account->webhook_secret),
                ]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/ziina-accounts/Create');
    }

    public function store(StoreZiinaAccountRequest $request): RedirectResponse
    {
        $account = new ZiinaAccount($request->safe()->except(['api_key']));
        $account->api_key = $request->validated('api_key');
        $account->save();

        return redirect()->route('admin.ziina-accounts.index')->with('success', 'Ziina account saved.');
    }

    public function edit(ZiinaAccount $ziinaAccount): Response
    {
        return Inertia::render('admin/ziina-accounts/Edit', [
            'ziinaAccount' => [
                'id' => $ziinaAccount->id,
                'account_name' => $ziinaAccount->account_name,
                'prefix' => $ziinaAccount->prefix,
                'is_test_mode' => $ziinaAccount->is_test_mode,
                'is_active' => $ziinaAccount->is_active,
                'has_webhook' => ! empty($ziinaAccount->webhook_secret),
                // api_key and webhook_secret: NEVER included
            ],
        ]);
    }

    public function update(UpdateZiinaAccountRequest $request, ZiinaAccount $ziinaAccount): RedirectResponse
    {
        if ($request->filled('api_key')) {
            $ziinaAccount->api_key = $request->validated('api_key');
            // The old secret belongs to the old key: the webhook must be registered again.
            $ziinaAccount->webhook_secret = null;
        }

        $ziinaAccount->fill($request->safe()->except(['api_key']));
        $ziinaAccount->save();

        return redirect()->route('admin.ziina-accounts.index')->with('success', 'Ziina account updated.');
    }

    public function deactivate(ZiinaAccount $ziinaAccount): RedirectResponse
    {
        $ziinaAccount->update(['is_active' => false]);

        return redirect()->route('admin.ziina-accounts.index')->with('success', 'Account deactivated.');
    }

    public function activate(ZiinaAccount $ziinaAccount): RedirectResponse
    {
        $ziinaAccount->update(['is_active' => true]);

        return redirect()->route('admin.ziina-accounts.index')->with('success', 'Account activated.');
    }

    public function destroy(ZiinaAccount $ziinaAccount): RedirectResponse
    {
        if (Payment::withTrashed()->where('ziina_account_id', $ziinaAccount->id)->exists() || $ziinaAccount->intents()->exists()) {
            return redirect()->route('admin.ziina-accounts.index')
                ->with('error', 'Cannot delete an account that has payments.');
        }

        $ziinaAccount->delete();

        return redirect()->route('admin.ziina-accounts.index')->with('success', 'Ziina account deleted.');
    }
}
