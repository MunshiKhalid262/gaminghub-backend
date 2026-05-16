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
        Schema::create('teams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('team_name'); // Team Name *
            $table->text('team_description'); // Team Description *
            $table->uuid('primary_game_id')->nullable(); // Primary Game
            $table->string('region')->nullable(); // Region
            $table->integer('team_size')->nullable(); // Team_size
            $table->boolean('team_is_private')->default(false); // Team_is_private
            $table->text('additional_requirements')->nullable(); // Additional Requirements
            $table->timestamps();
            $table->softDeletes();

            // Foreign key for primary_game_id
            $table->foreign('primary_game_id')->references('id')->on('games')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teams');
    }
};

