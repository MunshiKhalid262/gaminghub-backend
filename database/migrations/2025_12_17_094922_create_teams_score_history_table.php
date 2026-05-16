<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('teams_score_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('quest_id')->nullable();
            $table->integer('points')->default(0);
            $table->enum('type', ['earn', 'redeem'])->default('earn');
            $table->integer('points_left')->default(0);
            $table->integer('points_used')->default(0);
            $table->string('status')->default('active'); // active, expired, revoked
            $table->timestamps();

            $table->foreign('team_id')->references('id')->on('teams')->onDelete('cascade');
            $table->foreign('quest_id')->references('id')->on('quests')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teams_score_history');
    }
};
