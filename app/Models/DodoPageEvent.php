<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A diagnostic report from the Dodo embed pay page (spec 0018). Display only, never decides a status. */
class DodoPageEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['payment_id', 'event', 'code', 'message', 'client_info'];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
