<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Short pay link code (/p/{short_code}). Nullable: payments created before this
    // column keep using their uuid link, only new payments get a code.
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('short_code', 12)->nullable()->unique()->after('uuid');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['short_code']);
            $table->dropColumn('short_code');
        });
    }
};
