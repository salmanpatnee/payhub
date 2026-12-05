<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dodo Payments (spec 0017). Purely additive: appends 'dodo' to the provider enum and adds the
     * account FK (restrictOnDelete, so a webhook URL never points at a missing account), the session
     * columns and Dodo's payment id (written only by the webhook job).
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('dodo_account_id')->nullable()->after('worldpay_account_id')
                ->constrained()->restrictOnDelete();
            $table->string('dodo_session_id')->nullable()->index();
            $table->text('dodo_checkout_url')->nullable();
            $table->timestamp('dodo_session_expires_at')->nullable();
            $table->string('dodo_payment_id')->nullable()->unique();
        });

        // Native change() keeps this portable across MySQL (prod) and SQLite (tests).
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo'])->default('stripe')->change();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dodo_account_id');
            $table->dropUnique(['dodo_payment_id']);
            $table->dropIndex(['dodo_session_id']);
            $table->dropColumn(['dodo_session_id', 'dodo_checkout_url', 'dodo_session_expires_at', 'dodo_payment_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay'])->default('stripe')->change();
        });
    }
};
