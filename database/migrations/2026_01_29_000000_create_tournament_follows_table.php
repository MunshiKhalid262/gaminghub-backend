<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Tracks which users follow which tournaments (user_id + tournament_id).
     */
    public function up(): void
    {
        Schema::create('tournament_follows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');       // follower
            $table->uuid('tournament_id'); // followed tournament
            $table->timestamps();

            $table->unique(['user_id', 'tournament_id']);
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('tournament_id')->references('id')->on('tournaments')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_follows');
    }
};
