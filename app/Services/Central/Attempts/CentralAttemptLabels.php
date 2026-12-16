<?php

namespace App\Services\Central\Attempts;

/**
 * The fixed list of attempt reasons the central dashboard may see (spec 0021).
 * Reasons are never copied from a source row, so no gateway text can leave PayHub.
 */
final class CentralAttemptLabels
{
    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const PENDING = 'pending';

    public const UNCLEAR = 'unclear';

    public const CANCELLED = 'cancelled';

    public const PAID = 'Payment succeeded';

    public const FAILED_GENERIC = 'Payment failed';

    public const DECLINED = 'Card declined';

    public const THREE_DS_FAILED = '3D Secure failed';

    public const THREE_DS_REQUIRED = '3D Secure required';

    public const CHECK_DETAILS = 'Card details need checking';

    public const GATEWAY_ERROR = 'Gateway error';

    public const STARTED = 'Payment started';

    public const HELD = 'Held for review';

    public const AWAITING_SETTLEMENT = 'Approved, awaiting settlement';

    public const TIMED_OUT = 'Timed out, checking';

    public const AMOUNT_MISMATCH = 'Amount did not match';

    public const STATUS_CHECK_FAILED = 'Status check failed';

    public const CANCELLED_GENERIC = 'Cancelled';

    public const ABANDONED = 'Abandoned before paying';

    public const CLOSED = 'Payment link closed';

    /** Fallback label for a normalised status when the source word is not recognised. */
    public static function generic(string $status): string
    {
        return match ($status) {
            self::SUCCEEDED => self::PAID,
            self::FAILED => self::FAILED_GENERIC,
            self::PENDING => self::STARTED,
            self::UNCLEAR => self::TIMED_OUT,
            default => self::CANCELLED_GENERIC,
        };
    }
}
