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
        Schema::table('leaderboard', function (Blueprint $table) {
            $table->unique(['user_id', 'leaderboard_date'], 'unique_user_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leaderboard', function (Blueprint $table) {
            $table->dropUnique('unique_user_date');
        });
    }
};
