<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaddleAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'account_name', 'prefix', 'client_token', 'environment', 'product_id', 'is_active',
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
}
