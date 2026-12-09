<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Screenshot of the client's success page. The browser captures it and uploads it here; the
 * file is a convenience copy kept on the private disk. It never decides payment status.
 */
class PaymentProofController extends Controller
{
    private const DISK = 'local';

    private const MAX_KILOBYTES = 3072;

    /** Public, client side upload. Only a completed payment may take a screenshot. */
    public function store(Request $request, Payment $payment): JsonResponse
    {
        // The success page can open before the webhook lands, so the page retries on 409.
        if ($payment->status !== 'completed') {
            return response()->json(['stored' => false, 'reason' => 'not_completed'], 409);
        }

        $request->validate([
            'proof' => ['required', 'file', 'mimetypes:image/png,image/jpeg', 'max:'.self::MAX_KILOBYTES],
        ]);

        $file = $request->file('proof');

        // Mime sniffing above is from the file bytes; also make sure it decodes as an image.
        $info = @getimagesize($file->getRealPath());
        if ($info === false || $info[0] < 100 || $info[1] < 100 || $info[0] > 6000 || $info[1] > 12000) {
            return response()->json(['stored' => false, 'reason' => 'invalid_image'], 422);
        }

        $disk = Storage::disk(self::DISK);
        $extension = $info[2] === IMAGETYPE_JPEG ? 'jpg' : 'png';
        $path = 'proofs/'.$payment->uuid.'-'.Str::random(8).'.'.$extension;

        $disk->putFileAs('proofs', $file, basename($path));

        $old = $payment->proof_path;
        $payment->forceFill(['proof_path' => $path, 'proof_uploaded_at' => now()])->save();

        if ($old && $old !== $path) {
            $disk->delete($old);
        }

        return response()->json(['stored' => true]);
    }

    /** Admin/agent side: same rule as the payment detail page. */
    public function show(Payment $payment): StreamedResponse
    {
        Gate::authorize('view', $payment);

        $disk = Storage::disk(self::DISK);
        abort_unless($payment->proof_path && $disk->exists($payment->proof_path), 404);

        return $disk->response($payment->proof_path, null, [
            'Content-Type' => str_ends_with($payment->proof_path, '.jpg') ? 'image/jpeg' : 'image/png',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
