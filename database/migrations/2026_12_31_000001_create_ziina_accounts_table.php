<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Ziina is the fourteenth payment provider (spec 0024). api_key and webhook_secret hold encrypted values. */
    public function up(): void
    {
        Schema::create('ziina_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('account_name');
            $table->string('prefix')->nullable();
            $table->text('api_key');
            $table->text('webhook_secret')->nullable();
            $table->boolean('is_test_mode')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ziina_accounts');
    }
};
