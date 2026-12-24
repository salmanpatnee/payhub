<?php

namespace App\Http\Controllers;

use App\Enums\PaymentProvider;
use App\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The account's default payment link (spec 0019, AC-6). Paddle forces one and appends `?_ptxn=txn_...`.
 * It only redirects to the payment's own pay page; it never changes a status and never calls Paddle.
 */
class PaddleCheckoutLinkController extends Controller
{
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $id = $request->query('_ptxn');

        $payment = is_string($id) && preg_match('/^[A-Za-z0-9_]{1,64}$/', $id) === 1
            ? Payment::withTrashed()
                ->with('brand')
                ->where('provider', PaymentProvider::Paddle->value)
                ->where('paddle_transaction_id', $id)
                ->first()
            : null;

        if ($payment !== null && ! $payment->trashed()) {
            return redirect()->route('pay.show', $payment);
        }

        $brand = $payment?->brand;

        return Inertia::render('ClientPayment/Unavailable', [
            'status' => 'cancelled',
            'brand' => [
                'name' => $brand?->name ?? 'Payment',
                'slug' => $brand?->slug ?? 'payment',
                'logo_url' => $brand?->logo_path ? asset('storage/'.$brand->logo_path) : null,
                'primary_color' => $brand?->primary_color ?? '#0f172a',
                'secondary_color' => $brand?->secondary_color ?? '#0f172a',
            ],
        ]);
    }
}
