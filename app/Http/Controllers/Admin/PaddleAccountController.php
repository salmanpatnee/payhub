<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorePaddleAccountRequest;
use App\Http\Requests\Admin\UpdatePaddleAccountRequest;
use App\Models\PaddleAccount;
use App\Services\Paddle\PaddleClient;
use App\Services\Paddle\PaddleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PaddleAccountController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/paddle-accounts/Index', [
            'paddleAccounts' => PaddleAccount::orderBy('account_name')
                ->get()
                ->map(fn (PaddleAccount $account) => [
                    'id' => $account->id,
                    'account_name' => $account->account_name,
                    'prefix' => $account->prefix,
                    'environment' => $account->environment,
                    'product_id' => $account->product_id,
                    'is_active' => $account->is_active,
                ]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/paddle-accounts/Create', [
            'defaultPaymentLink' => url('paddle/checkout'),
        ]);
    }

    public function store(StorePaddleAccountRequest $request): RedirectResponse
    {
        $account = new PaddleAccount($request->safe()->except(['api_key', 'webhook_secret']));
        $account->api_key = $request->validated('api_key');

        if ($request->filled('webhook_secret')) {
            $account->webhook_secret = $request->validated('webhook_secret');
        }

        $account->save();

        return redirect()->route('admin.paddle-accounts.index')
            ->with('success', 'Paddle account saved.');
    }

    public function edit(PaddleAccount $paddleAccount): Response
    {
        return Inertia::render('admin/paddle-accounts/Edit', [
            'paddleAccount' => [
                'id' => $paddleAccount->id,
                'account_name' => $paddleAccount->account_name,
                'prefix' => $paddleAccount->prefix,
                'environment' => $paddleAccount->environment,
                'client_token' => $paddleAccount->client_token,
                'product_id' => $paddleAccount->product_id,
                'is_active' => $paddleAccount->is_active,
                'has_api_key' => ! empty($paddleAccount->api_key),
                'has_webhook_secret' => ! empty($paddleAccount->webhook_secret),
                'webhook_endpoint_url' => route('webhook.paddle', $paddleAccount),
                'default_payment_link' => url('paddle/checkout'),
                // api_key and webhook_secret: NEVER included, only the has_* flags
            ],
        ]);
    }

    public function update(UpdatePaddleAccountRequest $request, PaddleAccount $paddleAccount): RedirectResponse
    {
        if ($request->filled('api_key')) {
            $paddleAccount->api_key = $request->validated('api_key');
        }

        if ($request->filled('webhook_secret')) {
            $paddleAccount->webhook_secret = $request->validated('webhook_secret');
        }

        $paddleAccount->fill($request->safe()->except(['api_key', 'webhook_secret']));
        $paddleAccount->save();

        return redirect()->route('admin.paddle-accounts.index')
            ->with('success', 'Paddle account updated.');
    }

    public function deactivate(PaddleAccount $paddleAccount): RedirectResponse
    {
        $paddleAccount->update(['is_active' => false]);

        return redirect()->route('admin.paddle-accounts.index')
            ->with('success', 'Account deactivated.');
    }

    public function activate(PaddleAccount $paddleAccount): RedirectResponse
    {
        $paddleAccount->update(['is_active' => true]);

        return redirect()->route('admin.paddle-accounts.index')
            ->with('success', 'Account activated.');
    }

    public function destroy(PaddleAccount $paddleAccount): RedirectResponse
    {
        // Deleted payments count too: the webhook URL must never point at a missing account.
        if ($paddleAccount->payments()->withTrashed()->exists()) {
            return redirect()->route('admin.paddle-accounts.index')
                ->with('error', 'Cannot delete an account that has payments.');
        }

        $paddleAccount->delete();

        return redirect()->route('admin.paddle-accounts.index')
            ->with('success', 'Paddle account deleted.');
    }

    /** Test the values typed on the Create form, before anything is saved. */
    public function testKeyConnection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'api_key' => ['required', 'string', 'max:512'],
            'environment' => ['required', Rule::in(['sandbox', 'live'])],
            'client_token' => ['nullable', 'string', 'max:255'],
            'product_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        return $this->connectionResult($data['api_key'], $data['environment'], $data['client_token'] ?? null, $data['product_id']);
    }

    public function testStoredConnection(PaddleAccount $paddleAccount): RedirectResponse
    {
        return $this->connectionResult($paddleAccount->api_key, $paddleAccount->environment, $paddleAccount->client_token, $paddleAccount->product_id);
    }

    /**
     * Reads the saved product with a per account client, never a global key. Nothing is saved.
     * Every failure is a fixed plain message naming the problem (AC-2).
     */
    private function connectionResult(string $apiKey, string $environment, ?string $clientToken, string $productId): RedirectResponse
    {
        if (str_starts_with($apiKey, 'pdl_sdbx_apikey_') && $environment !== 'sandbox') {
            return back()->withErrors(['paddle_api' => 'This is a sandbox key. It only works with the sandbox environment.']);
        }

        if (str_starts_with($apiKey, 'pdl_live_apikey_') && $environment !== 'live') {
            return back()->withErrors(['paddle_api' => 'This is a live key. It only works with the live environment.']);
        }

        if ($clientToken !== null && $clientToken !== '') {
            if (str_starts_with($clientToken, 'test_') && $environment !== 'sandbox') {
                return back()->withErrors(['paddle_api' => 'This client token is for the sandbox. It does not match the chosen environment.']);
            }

            if (str_starts_with($clientToken, 'live_') && $environment !== 'live') {
                return back()->withErrors(['paddle_api' => 'This client token is for live. It does not match the chosen environment.']);
            }
        }

        $client = app()->make(PaddleClient::class, ['apiKey' => $apiKey, 'environment' => $environment]);

        try {
            $facts = $client->product($productId);
        } catch (PaddleException $e) {
            return back()->withErrors(['paddle_api' => match (true) {
                $e->isNetwork() => 'Could not connect to Paddle. Check your network and try again.',
                $e->reason === PaddleException::UNREADABLE => 'Paddle returned a reply that PayHub cannot read.',
                in_array($e->errorCode, ['authentication_missing', 'authentication_malformed', 'authentication_failed', 'invalid_token'], true) => 'Wrong key. Paddle did not accept this API key for the chosen environment.',
                in_array($e->errorCode, ['forbidden', 'permission_denied'], true) => 'Missing permission. This API key cannot read products.',
                in_array($e->errorCode, ['not_found', 'entity_not_found'], true) => 'The product was not found. Check the product id and the environment.',
                default => 'Paddle returned an unexpected reply. Please try again.',
            }]);
        }

        if (! $facts['active']) {
            return back()->withErrors(['paddle_api' => 'The product is not active. Activate it in Paddle, then test again.']);
        }

        return back();
    }
}
