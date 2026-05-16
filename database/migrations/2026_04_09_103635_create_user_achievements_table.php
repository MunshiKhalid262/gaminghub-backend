<?php

// database/migrations/xxxx_create_user_achievements_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_achievements', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->uuid('user_id');
            $table->uuid('achievement_id');

            $table->timestamp('earned_at');
            $table->timestamp('notified_at')->nullable(); // for push/bell notification later

            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('achievement_id')->references('id')->on('achievements')->cascadeOnDelete();

            // A user can only earn the same achievement once
            $table->unique(['user_id', 'achievement_id']);

            $table->index('user_id');
            $table->index('achievement_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_achievements');
    }
};
