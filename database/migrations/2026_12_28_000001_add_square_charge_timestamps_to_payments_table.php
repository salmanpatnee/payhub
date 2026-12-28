<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Backstop for a Square charge whose synchronous CreatePayment call fails with a network
     * error, timeout or 5xx: without a marker stamped before the call, a sweep has no way to
     * scope its age window to payments that actually had a charge attempted. Mirrors
     * kurv_charge_started_at / kurv_last_lookup_at and worldpay_charge_started_at /
     * worldpay_last_lookup_at.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('square_charge_started_at')->nullable()->after('square_payment_id');
            $table->timestamp('square_last_lookup_at')->nullable()->after('square_charge_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['square_charge_started_at', 'square_last_lookup_at']);
        });
    }
};
