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
        Schema::create('teams_trophies_own', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('trophy_id'); // Trophy ID (can reference any trophy system)
            $table->date('won_date'); // Date when the team won the trophy
            $table->string('trophy_name')->nullable(); // Name of the trophy (for reference)
            $table->text('description')->nullable(); // Description of the trophy or achievement
            $table->string('source')->nullable(); // Source of the trophy (e.g., 'tournament', 'league', 'championship')
            $table->text('notes')->nullable(); // Additional notes
            $table->timestamps();
            $table->softDeletes();

            // Foreign keys
            $table->foreign('team_id')->references('id')->on('teams')->onDelete('cascade');

            // Indexes for better query performance
            $table->index('team_id');
            $table->index('trophy_id');
            $table->index('won_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teams_trophies_own');
    }
};
