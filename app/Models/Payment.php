<?php

namespace App\Models;

use App\Enums\PaymentProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Payment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid', 'short_code', 'reference_code', 'provider', 'brand_id',
        'stripe_account_id', 'revolut_account_id', 'square_account_id', 'viva_account_id', 'clover_account_id', 'mpgs_account_id', 'authorizenet_account_id', 'whop_account_id', 'kurv_account_id', 'nmi_account_id', 'worldpay_account_id', 'dodo_account_id', 'paddle_account_id', 'ziina_account_id', 'ziina_intent_id',
        'user_id', 'relationship_manager_id',
        'amount', 'currency', 'status',
        'client_email', 'client_name',
        'service', 'package', 'note', 'country',
        'stripe_payment_intent_id', 'revolut_order_id', 'square_payment_id', 'square_charge_started_at', 'square_last_lookup_at',
        'viva_transaction_id', 'viva_order_code', 'expires_at', 'paid_at',
        'clover_payment_id', 'mpgs_order_id', 'authorizenet_transaction_id', 'dodo_session_id', 'dodo_checkout_url', 'dodo_session_expires_at', 'dodo_payment_id', 'paddle_transaction_id', 'whop_payment_id', 'whop_charge_started_at', 'whop_checkout_configuration_id', 'whop_purchase_url',
        'kurv_request_id', 'kurv_payment_url', 'kurv_payment_id', 'kurv_charge_started_at', 'kurv_last_lookup_at', 'kurv_link_closed_at',
        'authorizenet_first_attempt_at', 'authorizenet_last_attempt_at',
        'nmi_order_id', 'nmi_transaction_id', 'nmi_first_attempt_at', 'nmi_last_attempt_at',
        'worldpay_payment_id', 'worldpay_charge_started_at', 'worldpay_last_lookup_at',
        'card_locked_until', 'card_attempts_since',
        'proof_path', 'proof_uploaded_at',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Payment $payment): void {
            if (empty($payment->uuid)) {
                $payment->uuid = (string) Str::uuid();
            }
            if (empty($payment->short_code)) {
                $payment->short_code = static::generateShortCode();
            }
            if (empty($payment->reference_code)) {
                // Lock held until the enclosing transaction commits (which includes
                // the INSERT) so concurrent creates can't compute the same code.
                // The create call must run inside a DB transaction — see
                // PaymentController::createPaymentWithRetry().
                //
                // withTrashed(): the reference_code unique index covers soft-deleted
                // rows too, so the max MUST include trashed rows — otherwise a deleted
                // payment's code gets regenerated and collides with the dead row.
                $payment->reference_code = max(Payment::withTrashed()->lockForUpdate()->max('reference_code') ?? 0, 1000) + 1;
            }
        });
    }

    public const SHORT_CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public const SHORT_CODE_LENGTH = 10;

    /**
     * Random code for the short pay link (/p/{code}). Lowercase only because the
     * unique index may be case-insensitive; no look-alike characters (0 o 1 l i).
     */
    public static function generateShortCode(): string
    {
        $max = strlen(self::SHORT_CODE_ALPHABET) - 1;

        do {
            $code = '';
            for ($i = 0; $i < self::SHORT_CODE_LENGTH; $i++) {
                $code .= self::SHORT_CODE_ALPHABET[random_int(0, $max)];
            }
        } while (static::withTrashed()->where('short_code', $code)->exists());

        return $code;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'uuid' => 'string',
            'reference_code' => 'integer',
            'provider' => PaymentProvider::class,
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'whop_charge_started_at' => 'datetime',
            'dodo_session_expires_at' => 'datetime',
            'kurv_charge_started_at' => 'datetime',
            'kurv_last_lookup_at' => 'datetime',
            'square_charge_started_at' => 'datetime',
            'square_last_lookup_at' => 'datetime',
            'kurv_link_closed_at' => 'datetime',
            'authorizenet_first_attempt_at' => 'datetime',
            'authorizenet_last_attempt_at' => 'datetime',
            'nmi_first_attempt_at' => 'datetime',
            'nmi_last_attempt_at' => 'datetime',
            'worldpay_charge_started_at' => 'datetime',
            'worldpay_last_lookup_at' => 'datetime',
            'card_locked_until' => 'datetime',
            'card_attempts_since' => 'datetime',
            'proof_uploaded_at' => 'datetime',
            'portal_notified_at' => 'datetime',
            'portal_next_attempt_at' => 'datetime',
        ];
    }

    public function isCardLocked(): bool
    {
        return $this->card_locked_until?->isFuture() ?? false;
    }

    /**
     * @param  Builder<Payment>  $query
     */
    public function scopeCardLocked(Builder $query): void
    {
        $query->where('card_locked_until', '>', now());
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function stripeAccount(): BelongsTo
    {
        return $this->belongsTo(StripeAccount::class);
    }

    public function revolutAccount(): BelongsTo
    {
        return $this->belongsTo(RevolutAccount::class);
    }

    public function squareAccount(): BelongsTo
    {
        return $this->belongsTo(SquareAccount::class);
    }

    public function vivaAccount(): BelongsTo
    {
        return $this->belongsTo(VivaAccount::class);
    }

    public function cloverAccount(): BelongsTo
    {
        return $this->belongsTo(CloverAccount::class);
    }

    public function mpgsAccount(): BelongsTo
    {
        return $this->belongsTo(MpgsAccount::class);
    }

    public function authorizenetAccount(): BelongsTo
    {
        return $this->belongsTo(AuthorizenetAccount::class);
    }

    public function dodoAccount(): BelongsTo
    {
        return $this->belongsTo(DodoAccount::class);
    }

    public function paddleAccount(): BelongsTo
    {
        return $this->belongsTo(PaddleAccount::class);
    }

    public function whopAccount(): BelongsTo
    {
        return $this->belongsTo(WhopAccount::class);
    }

    public function ziinaAccount(): BelongsTo
    {
        return $this->belongsTo(ZiinaAccount::class);
    }

    /** Every Ziina link made for this payment (spec 0024). */
    public function ziinaIntents(): HasMany
    {
        return $this->hasMany(ZiinaIntent::class);
    }

    /** The intent that paid, else the latest one: what the badge, the reference and the portal read. */
    public function currentZiinaIntent(): ?ZiinaIntent
    {
        if ($this->provider !== PaymentProvider::Ziina) {
            return null;
        }

        return $this->ziina_intent_id !== null
            ? $this->ziinaIntents->firstWhere('intent_id', $this->ziina_intent_id)
            : $this->ziinaIntents->sortByDesc('id')->first();
    }

    /** True while a link may still be paid, so amount, currency, account, brand and deletion are locked (spec 0024, AC-10). */
    public function hasOpenZiinaLink(): bool
    {
        return $this->provider === PaymentProvider::Ziina && $this->ziinaIntents()->notClosed()->exists();
    }

    public function kurvAccount(): BelongsTo
    {
        return $this->belongsTo(KurvAccount::class);
    }

    public function nmiAccount(): BelongsTo
    {
        return $this->belongsTo(NmiAccount::class);
    }

    public function worldpayAccount(): BelongsTo
    {
        return $this->belongsTo(WorldpayAccount::class);
    }

    public function worldpayPages(): HasMany
    {
        return $this->hasMany(WorldpayPage::class);
    }

    public function worldpayChargeAttempts(): HasMany
    {
        return $this->hasMany(WorldpayChargeAttempt::class);
    }

    public function worldpayLookupAttempts(): HasMany
    {
        return $this->hasMany(WorldpayLookupAttempt::class);
    }

    public function worldpayPageReturns(): HasMany
    {
        return $this->hasMany(WorldpayPageReturn::class);
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }

    public function dodoPageEvents(): HasMany
    {
        return $this->hasMany(DodoPageEvent::class);
    }

    public function paddlePageEvents(): HasMany
    {
        return $this->hasMany(PaddlePageEvent::class);
    }

    public function nmiChargeAttempts(): HasMany
    {
        return $this->hasMany(NmiChargeAttempt::class);
    }

    public function kurvLookupAttempts(): HasMany
    {
        return $this->hasMany(KurvLookupAttempt::class);
    }

    public function mpgsChargeAttempts(): HasMany
    {
        return $this->hasMany(MpgsChargeAttempt::class);
    }

    public function authorizenetChargeAttempts(): HasMany
    {
        return $this->hasMany(AuthorizenetChargeAttempt::class);
    }

    public function cloverChargeAttempts(): HasMany
    {
        return $this->hasMany(CloverChargeAttempt::class);
    }

    /**
     * Reference code prefixed with the processing account's prefix (resolved by
     * provider), e.g. "ACME-001234". Falls back to "#001234" when no prefix.
     *
     * Match arms are exhaustive by design (no default) so an unhandled provider
     * throws UnhandledMatchError instead of silently resolving to Stripe's
     * account — see git history for the Square CSV export bugs this pattern
     * previously caused.
     */
    public function formattedReferenceCode(): string
    {
        $prefix = match ($this->provider) {
            PaymentProvider::Stripe => $this->stripeAccount?->prefix,
            PaymentProvider::Revolut => $this->revolutAccount?->prefix,
            PaymentProvider::Square => $this->squareAccount?->prefix,
            PaymentProvider::Viva => $this->vivaAccount?->prefix,
            PaymentProvider::Clover => $this->cloverAccount?->prefix,
            PaymentProvider::Mpgs => $this->mpgsAccount?->prefix,
            PaymentProvider::Authorizenet => $this->authorizenetAccount?->prefix,
            PaymentProvider::Whop => $this->whopAccount?->prefix,
            PaymentProvider::Kurv => $this->kurvAccount?->prefix,
            PaymentProvider::Nmi => $this->nmiAccount?->prefix,
            PaymentProvider::Worldpay => $this->worldpayAccount?->prefix,
            PaymentProvider::Dodo => $this->dodoAccount?->prefix,
            PaymentProvider::Paddle => $this->paddleAccount?->prefix,
            PaymentProvider::Ziina => $this->ziinaAccount?->prefix,
        };
        $number = str_pad((string) ($this->reference_code ?? 0), 6, '0', STR_PAD_LEFT);

        return $prefix ? "{$prefix}-{$number}" : "#{$number}";
    }

    /**
     * URL-safe reference code for the shareable pay link (/pay/{uuid}/{ref}):
     * "PREFIX-000000", or just "000000" when the account has no prefix (no '#').
     * Display only; never used for lookup.
     */
    public function urlReference(): ?string
    {
        if ($this->reference_code === null) {
            return null;
        }

        return preg_replace('/[^A-Za-z0-9_-]/', '', ltrim($this->formattedReferenceCode(), '#'));
    }

    /**
     * Display name of the payment account that processed (or will process) this
     * payment, resolved by provider. Null if the account is missing.
     *
     * Match arms are exhaustive by design — see formattedReferenceCode() note.
     */
    public function providerAccountName(): ?string
    {
        return match ($this->provider) {
            PaymentProvider::Stripe => $this->stripeAccount?->account_name,
            PaymentProvider::Revolut => $this->revolutAccount?->account_name,
            PaymentProvider::Square => $this->squareAccount?->account_name,
            PaymentProvider::Viva => $this->vivaAccount?->account_name,
            PaymentProvider::Clover => $this->cloverAccount?->account_name,
            PaymentProvider::Mpgs => $this->mpgsAccount?->account_name,
            PaymentProvider::Authorizenet => $this->authorizenetAccount?->account_name,
            PaymentProvider::Whop => $this->whopAccount?->account_name,
            PaymentProvider::Kurv => $this->kurvAccount?->account_name,
            PaymentProvider::Nmi => $this->nmiAccount?->account_name,
            PaymentProvider::Worldpay => $this->worldpayAccount?->account_name,
            PaymentProvider::Dodo => $this->dodoAccount?->account_name,
            PaymentProvider::Paddle => $this->paddleAccount?->account_name,
            PaymentProvider::Ziina => $this->ziinaAccount?->account_name,
        };
    }

    /**
     * Unified account name accessor for cross-provider reporting.
     */
    public function getAccountNameAttribute(): ?string
    {
        return $this->providerAccountName();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function relationshipManager(): BelongsTo
    {
        return $this->belongsTo(RelationshipManager::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(PaymentConsent::class);
    }
}
