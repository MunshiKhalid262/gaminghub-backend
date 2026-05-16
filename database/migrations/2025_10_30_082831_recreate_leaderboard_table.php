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
        // 🗑️ Drop old leaderboard table if exists
        Schema::dropIfExists('leaderboard');

        // 🏗️ Create new leaderboard table
        Schema::create('leaderboard', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->onDelete('cascade');

            // 🗓️ Date snapshot for the leaderboard
            $table->date('leaderboard_date')->index();

            // 🧮 Aggregated fields
            $table->integer('total_points')->default(0);
            $table->integer('earned_points')->default(0);
            $table->integer('redeemed_points')->default(0);

            // 🕒 Recent activity tracking
            $table->integer('last_earned_points')->nullable();
            $table->string('last_points_type')->nullable(); // e.g., earn/redeem
            $table->timestamp('last_activity_time')->nullable();

            // 🏆 Rank for the day
            $table->unsignedInteger('rank')->nullable()->index();

            // 📊 Type column (daily, weekly, overall)
            $table->enum('leaderboard_type', ['daily', 'weekly', 'overall'])->default('daily')->index();

            // 🌍 Optional regional filters
            $table->string('country', 5)->nullable()->index();

            $table->timestamps();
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
