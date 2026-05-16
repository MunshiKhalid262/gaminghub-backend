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
            $table->integer('last_earned_points')
                ->default(0)
                ->after('total_points')
                ->comment('Points of the most recent transaction (can be positive or negative)');

            $table->enum('last_points_type', ['earn', 'redeem'])
                ->nullable()
                ->after('last_earned_points')
                ->comment('Type of the most recent point transaction');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('leaderboard', function (Blueprint $table) {
            $table->dropColumn(['last_earned_points', 'last_points_type']);
        });
    }
};
