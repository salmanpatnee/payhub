<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreDodoAccountRequest;
use App\Http\Requests\Admin\UpdateDodoAccountRequest;
use App\Models\DodoAccount;
use App\Services\Dodo\DodoClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DodoAccountController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/dodo-accounts/Index', [
            'dodoAccounts' => DodoAccount::orderBy('account_name')
                ->get()
                ->map(fn (DodoAccount $account) => [
                    'id' => $account->id,
                    'account_name' => $account->account_name,
                    'prefix' => $account->prefix,
                    'environment' => $account->environment,
                    'product_id_usd' => $account->product_id_usd,
                    'product_id_gbp' => $account->product_id_gbp,
                    'is_active' => $account->is_active,
                ]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/dodo-accounts/Create');
    }

    public function store(StoreDodoAccountRequest $request): RedirectResponse
    {
        $account = new DodoAccount($request->safe()->except(['api_key', 'webhook_secret']));
        $account->api_key = $request->validated('api_key');

        if ($request->filled('webhook_secret')) {
            $account->webhook_secret = $request->validated('webhook_secret');
        }

        $account->save();

        return redirect()->route('admin.dodo-accounts.index')
            ->with('success', 'Dodo account saved.');
    }

    public function edit(DodoAccount $dodoAccount): Response
    {
        return Inertia::render('admin/dodo-accounts/Edit', [
            'dodoAccount' => [
                'id' => $dodoAccount->id,
                'account_name' => $dodoAccount->account_name,
                'prefix' => $dodoAccount->prefix,
                'environment' => $dodoAccount->environment,
                'checkout_mode' => $dodoAccount->checkout_mode,
                'product_id_usd' => $dodoAccount->product_id_usd,
                'product_id_gbp' => $dodoAccount->product_id_gbp,
                'is_active' => $dodoAccount->is_active,
                'has_api_key' => ! empty($dodoAccount->api_key),
                'has_webhook_secret' => ! empty($dodoAccount->webhook_secret),
                'webhook_endpoint_url' => route('webhook.dodo', $dodoAccount),
                // api_key and webhook_secret: NEVER included, only the has_* flags
            ],
        ]);
    }

    public function update(UpdateDodoAccountRequest $request, DodoAccount $dodoAccount): RedirectResponse
    {
        if ($request->filled('api_key')) {
            $dodoAccount->api_key = $request->validated('api_key');
        }

        if ($request->filled('webhook_secret')) {
            $dodoAccount->webhook_secret = $request->validated('webhook_secret');
        }

        $dodoAccount->fill($request->safe()->except(['api_key', 'webhook_secret']));
        $dodoAccount->save();

        return redirect()->route('admin.dodo-accounts.index')
            ->with('success', 'Dodo account updated.');
    }

    public function deactivate(DodoAccount $dodoAccount): RedirectResponse
    {
        $dodoAccount->update(['is_active' => false]);

        return redirect()->route('admin.dodo-accounts.index')
            ->with('success', 'Account deactivated.');
    }

    public function activate(DodoAccount $dodoAccount): RedirectResponse
    {
        $dodoAccount->update(['is_active' => true]);

        return redirect()->route('admin.dodo-accounts.index')
            ->with('success', 'Account activated.');
    }

    public function destroy(DodoAccount $dodoAccount): RedirectResponse
    {
        // Deleted payments count too: the webhook URL must never point at a missing account.
        if ($dodoAccount->payments()->withTrashed()->exists()) {
            return redirect()->route('admin.dodo-accounts.index')
                ->with('error', 'Cannot delete an account that has payments.');
        }

        $dodoAccount->delete();

        return redirect()->route('admin.dodo-accounts.index')
            ->with('success', 'Dodo account deleted.');
    }

    /** Test the values typed on the Create form, before anything is saved. */
    public function testKeyConnection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'api_key' => ['required', 'string', 'max:512'],
            'environment' => ['required', Rule::in(['test_mode', 'live_mode'])],
            'product_id_usd' => ['nullable', 'string', 'max:255'],
            'product_id_gbp' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->connectionResult($data['api_key'], $data['environment'], $data['product_id_usd'] ?? null, $data['product_id_gbp'] ?? null);
    }

    public function testStoredConnection(DodoAccount $dodoAccount): RedirectResponse
    {
        return $this->connectionResult($dodoAccount->api_key, $dodoAccount->environment, $dodoAccount->product_id_usd, $dodoAccount->product_id_gbp);
    }

    /**
     * Reads each saved product with a per account client, never a global key. Nothing is saved.
     * Every failure is a fixed plain message naming the product and the problem (AC-2).
     */
    private function connectionResult(string $apiKey, string $environment, ?string $usdId, ?string $gbpId): RedirectResponse
    {
        $products = array_filter(['usd' => $usdId, 'gbp' => $gbpId], fn ($id) => is_string($id) && $id !== '');

        if ($products === []) {
            return back()->withErrors(['dodo_api' => 'Save a USD or a GBP product id first, so there is something to test.']);
        }

        $client = app()->make(DodoClient::class, ['apiKey' => $apiKey, 'environment' => $environment]);

        foreach ($products as $currency => $productId) {
            $label = strtoupper($currency).' product';

            try {
                $facts = $client->product($productId);
            } catch (ConnectionException) {
                return back()->withErrors(['dodo_api' => 'Could not connect to Dodo. Check your network and try again.']);
            } catch (RequestException $e) {
                $status = $e->response->status();

                return back()->withErrors(['dodo_api' => match (true) {
                    $status === 401 => 'Wrong key. Dodo did not accept this API key for the chosen mode.',
                    $status === 403 => "Missing permission. This API key cannot read the {$label}.",
                    $status === 404 => "The {$label} was not found. Check the product id and the mode.",
                    default => 'Dodo returned an unexpected reply. Please try again.',
                }]);
            } catch (\Throwable) {
                return back()->withErrors(['dodo_api' => "Dodo returned a reply for the {$label} that PayHub cannot read."]);
            }

            $problem = match (true) {
                ! $facts['one_time'] => 'is not a one time product',
                ! $facts['pay_what_you_want'] => 'is not set to Pay What You Want',
                ! $facts['tax_inclusive'] => 'is not tax inclusive',
                $facts['currency'] !== $currency => 'is not in '.strtoupper($currency),
                $facts['minimum'] === null || $facts['minimum'] > (int) config("services.dodo.minimums.{$currency}") => 'has a minimum price above '.($currency === 'usd' ? '50 cents' : '30 pence'),
                default => null,
            };

            if ($problem !== null) {
                return back()->withErrors(['dodo_api' => "The {$label} {$problem}. Fix it in Dodo, then test again."]);
            }
        }

        return back();
    }
}
