<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Webhook idempotency for Paddle: one row per event `event_id` (spec 0019, AC-12). */
    public function up(): void
    {
        Schema::create('processed_paddle_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_paddle_events');
    }
};
