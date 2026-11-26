<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store avatar image as base64 data-URI directly in the database.
 * This makes avatars survive filesystem resets on Render / other PaaS hosts
 * where the ephemeral disk is wiped on every deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // LONGTEXT can hold ~4 MB of base64 data — sufficient for a resized profile photo.
            $table->longText('avatar_data')->nullable()->after('avatar_path');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('avatar_data');
        });
    }
};
