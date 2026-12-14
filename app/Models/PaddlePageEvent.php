<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A diagnostic report from the Paddle pay page (spec 0019, AC-15). Display only, never decides a status. */
class PaddlePageEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['payment_id', 'event', 'code', 'detail', 'client_info'];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
