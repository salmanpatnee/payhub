<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per Ziina link, so a late payment on a replaced link is still matched (spec 0024). */
    public function up(): void
    {
        Schema::create('ziina_intents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('ziina_account_id')->constrained()->restrictOnDelete();
            $table->string('intent_id')->unique();
            $table->text('redirect_url');
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);
            $table->dateTime('expires_at');
            $table->boolean('is_test');
            $table->string('last_status');
            $table->timestamp('checked_at')->nullable();
            $table->string('resolution')->nullable();
            $table->string('ziina_account_ref')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ziina_intents');
    }
};
