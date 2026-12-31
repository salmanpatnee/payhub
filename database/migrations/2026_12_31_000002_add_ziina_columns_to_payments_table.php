<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('ziina_account_id')->nullable()->after('paddle_account_id')
                ->constrained()->restrictOnDelete();
            // The intent that paid, set in the completing update only.
            $table->string('ziina_intent_id')->nullable()->index();
        });

        // Native change() keeps this portable across MySQL (prod) and SQLite (tests).
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo', 'paddle', 'ziina'])->default('stripe')->change();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ziina_account_id');
            $table->dropIndex(['ziina_intent_id']);
            $table->dropColumn('ziina_intent_id');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('provider', ['stripe', 'revolut', 'square', 'viva', 'clover', 'mpgs', 'authorizenet', 'whop', 'kurv', 'nmi', 'worldpay', 'dodo', 'paddle'])->default('stripe')->change();
        });
    }
};
