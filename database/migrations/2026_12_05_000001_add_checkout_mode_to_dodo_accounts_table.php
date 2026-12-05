<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dodo_accounts', function (Blueprint $table) {
            // 'redirect' (spec 0017 behavior) or 'embed' (spec 0018). Existing accounts stay on redirect.
            $table->string('checkout_mode')->default('redirect')->after('environment');
        });
    }

    public function down(): void
    {
        Schema::table('dodo_accounts', function (Blueprint $table) {
            $table->dropColumn('checkout_mode');
        });
    }
};
