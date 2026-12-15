<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Delivery state of the "payment completed" message to the sales portal (spec 0020).
    // portal_notified_at null means still to send; it is also set when delivery is given up.
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('portal_notified_at')->nullable();
            $table->unsignedSmallInteger('portal_attempts')->default(0);
            $table->timestamp('portal_next_attempt_at')->nullable();
            $table->string('portal_last_error', 255)->nullable();

            $table->index(['status', 'portal_notified_at', 'portal_next_attempt_at'], 'payments_portal_delivery_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_portal_delivery_index');
            $table->dropColumn(['portal_notified_at', 'portal_attempts', 'portal_next_attempt_at', 'portal_last_error']);
        });
    }
};
