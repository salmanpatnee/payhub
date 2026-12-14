<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Diagnostic rows reported by the Paddle pay page (spec 0019, AC-15). No secrets, no card values, no status.
        Schema::create('paddle_page_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('code', 64)->nullable();
            $table->string('detail', 255)->nullable();
            $table->string('client_info', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paddle_page_events');
    }
};
