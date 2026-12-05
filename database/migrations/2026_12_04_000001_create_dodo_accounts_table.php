<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dodo Payments is the twelfth payment provider (spec 0017). One table per account, no currency
     * lock (two product ids, one per currency). api_key and webhook_secret are TEXT columns holding encrypted values.
     */
    public function up(): void
    {
        Schema::create('dodo_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name');
            $table->string('prefix')->nullable();
            $table->text('api_key');
            $table->text('webhook_secret')->nullable();
            $table->string('environment')->default('test_mode');
            $table->string('product_id_usd')->nullable();
            $table->string('product_id_gbp')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dodo_accounts');
    }
};
