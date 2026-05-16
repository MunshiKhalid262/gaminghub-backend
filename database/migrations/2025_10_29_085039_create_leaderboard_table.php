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
        Schema::create('leaderboard', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->integer('total_points');
            $table->enum('leaderboard_type', ['weekly', 'monthly', 'yearly', 'overall'])->default('weekly');
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->integer('rank');
            $table->timestamps();

            // 🔒 Ensure no duplicate user record for same leaderboard period
            $table->unique(['user_id', 'leaderboard_type', 'start_date', 'end_date'], 'unique_leaderboard_user_period');

            $table->index(['leaderboard_type', 'start_date', 'end_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('leaderboard');
    }
};
