<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paddle (spec 0019). Purely additive: appends 'paddle' to the provider enum and adds the account FK
     * (restrictOnDelete, so a webhook URL never points at a missing account) and Paddle's transaction id
     * (written only by the checkout endpoint).
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('paddle_account_id')->nullable()->after('dodo_account_id')
                ->constrained()->restrictOnDelete();
            $table->string('paddle_transaction_id')->nullable()->unique();
        });

        // Native change() keeps this portable across MySQL (prod) and SQLite (tests).
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo', 'paddle'])->default('stripe')->change();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paddle_account_id');
            $table->dropUnique(['paddle_transaction_id']);
            $table->dropColumn('paddle_transaction_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo'])->default('stripe')->change();
        });
    }
};
