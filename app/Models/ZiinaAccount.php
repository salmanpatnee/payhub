<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ZiinaAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'account_name', 'prefix', 'is_test_mode', 'is_active',
        // api_key and webhook_secret are NOT mass-assignable, assign explicitly only
    ];

    protected $hidden = ['api_key', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'is_test_mode' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function intents(): HasMany
    {
        return $this->hasMany(ZiinaIntent::class);
    }

    /**
     * The API key may not change while a link can still need it: not closed, or under 72 hours old (spec 0024, AC-1).
     * A link with any resolution is finished with lookups, so it only counts while it is young.
     */
    public function hasLinkThatNeedsKey(): bool
    {
        return $this->intents()
            ->where(fn ($query) => $query
                ->where(fn ($open) => $open->openForLookup()->where('last_status', '!=', ZiinaIntent::STATUS_EXPIRED_FAILED))
                ->orWhere('created_at', '>=', now()->subHours((int) config('services.ziina.sweep_hours', 72))))
            ->exists();
    }
}
