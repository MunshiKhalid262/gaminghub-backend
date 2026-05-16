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
        Schema::create('reward_points_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('quest_id')->nullable();
            $table->integer('points')->default(0);
            $table->enum('type', ['earn', 'redeem'])->default('earn');
            $table->integer('points_left')->default(0);
            $table->integer('points_used')->default(0);
            $table->string('status')->default('active'); // active, expired, revoked
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reward_points_history');
    }
};
