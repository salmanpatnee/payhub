<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 0022 (AC-1): brands now come from PayHub Central. Archive instead of delete,
// and the hash of the downloaded logo so it is only fetched again when it changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dateTime('archived_at')->nullable()->after('secondary_color');
            $table->char('logo_hash', 64)->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->dropColumn(['archived_at', 'logo_hash']);
        });
    }
};
