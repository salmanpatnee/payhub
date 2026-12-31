<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One Ziina link (payment intent) made for a payment (spec 0024). */
class ZiinaIntent extends Model
{
    public const RESOLUTION_PAID = 'paid';

    public const RESOLUTION_MISMATCH = 'mismatch';

    public const RESOLUTION_DUPLICATE = 'duplicate';

    public const RESOLUTION_TEST_IGNORED = 'test_ignored';

    public const RESOLUTION_NOT_PAYABLE = 'not_payable';

    /** PayHub's own mark: Ziina still said `failed` when asked after the link had expired. */
    public const STATUS_EXPIRED_FAILED = 'expired_failed';

    private const CLOSED_STATUSES = ['canceled', self::STATUS_EXPIRED_FAILED];

    private const CLOSED_RESOLUTIONS = [self::RESOLUTION_TEST_IGNORED, self::RESOLUTION_DUPLICATE, self::RESOLUTION_NOT_PAYABLE];

    protected $fillable = [
        'payment_id', 'ziina_account_id', 'intent_id', 'redirect_url', 'amount', 'currency', 'expires_at',
        'is_test', 'last_status', 'checked_at', 'resolution', 'ziina_account_ref',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'is_test' => 'boolean',
            'expires_at' => 'datetime',
            'checked_at' => 'datetime',
        ];
    }

    /** Closed: canceled, failed and expired, or PayHub decided it can never pay this payment. A live `failed` link is not closed. */
    public function isClosed(): bool
    {
        return in_array($this->last_status, self::CLOSED_STATUSES, true) || in_array($this->resolution, self::CLOSED_RESOLUTIONS, true);
    }

    public function scopeNotClosed(Builder $query): void
    {
        $query->whereNotIn('last_status', self::CLOSED_STATUSES)
            ->where(fn ($q) => $q->whereNull('resolution')->orWhereNotIn('resolution', self::CLOSED_RESOLUTIONS));
    }

    /** Links the sweep and the poll still ask Ziina about: no resolution and not canceled. */
    public function scopeOpenForLookup(Builder $query): void
    {
        $query->whereNull('resolution')->where('last_status', '!=', 'canceled');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class)->withTrashed();
    }

    public function ziinaAccount(): BelongsTo
    {
        return $this->belongsTo(ZiinaAccount::class);
    }
}
