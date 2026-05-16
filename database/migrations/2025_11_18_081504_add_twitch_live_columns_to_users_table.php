<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('twitch_is_live')
                ->default(false)
                ->after('is_live')
                ->comment('Twitch real live status, updated by system');

            $table->string('twitch_stream_id')
                ->nullable()
                ->after('twitch_is_live')
                ->comment('Current Twitch stream ID for live session');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['twitch_is_live', 'twitch_stream_id']);
        });
    }
};
