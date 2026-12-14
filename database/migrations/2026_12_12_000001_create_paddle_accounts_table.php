<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paddle is the thirteenth payment provider (spec 0019). One product per account, no currency lock.
     * api_key and webhook_secret are TEXT columns holding encrypted values. client_token is public.
     */
    public function up(): void
    {
        Schema::create('paddle_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name');
            $table->string('prefix')->nullable();
            $table->text('api_key');
            $table->text('webhook_secret')->nullable();
            $table->string('client_token');
            $table->string('environment')->default('sandbox');
            $table->string('product_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddle_accounts');
    }
};
