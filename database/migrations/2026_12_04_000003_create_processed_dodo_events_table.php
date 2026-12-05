<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Webhook idempotency for Dodo: one row per `webhook-id` header (spec 0017, AC-12). */
    public function up(): void
    {
        Schema::create('processed_dodo_events', function (Blueprint $table) {
            $table->id();
            $table->string('webhook_id')->unique();
            $table->string('event_type');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_dodo_events');
    }
};
