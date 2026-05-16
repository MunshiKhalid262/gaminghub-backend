<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // store cover image key/path (nullable)
            $table->string('cover')->nullable()->after('avatar');

            // social / website links
            $table->string('website')->nullable()->after('cover');
            $table->string('discord_url')->nullable()->after('website');
            $table->string('twitter_url')->nullable()->after('discord_url');
            $table->string('instagram_url')->nullable()->after('twitter_url');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['cover', 'website', 'discord_url', 'twitter_url', 'instagram_url']);
        });
    }
};