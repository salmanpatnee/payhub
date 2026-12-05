<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Diagnostic rows reported by the Dodo embed pay page (spec 0018, AC-10). No secrets, no status.
        Schema::create('dodo_page_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('code', 64)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('client_info', 255)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dodo_page_events');
    }
};
