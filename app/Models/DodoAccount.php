<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DodoAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'account_name', 'prefix', 'environment', 'checkout_mode', 'product_id_usd', 'product_id_gbp', 'is_active',
        // api_key and webhook_secret are NOT mass-assignable, assign explicitly only
    ];

    protected $hidden = ['api_key', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** The saved Dodo product id for a payment currency (usd or gbp), or null. */
    public function productIdFor(?string $currency): ?string
    {
        $id = match (strtolower((string) $currency)) {
            'usd' => $this->product_id_usd,
            'gbp' => $this->product_id_gbp,
            default => null,
        };

        return is_string($id) && $id !== '' ? $id : null;
    }
}
