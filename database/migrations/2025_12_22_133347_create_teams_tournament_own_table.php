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
        Schema::create('teams_tournament_own', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('tournament_id');
            $table->date('won_date'); // Date when the team won the tournament
            $table->integer('position')->nullable(); // Position/rank in the tournament (1st, 2nd, 3rd, etc.)
            $table->decimal('prize_amount', 12, 2)->nullable(); // Prize amount won
            $table->string('prize_currency', 10)->nullable(); // Currency of the prize
            $table->text('notes')->nullable(); // Additional notes or description
            $table->timestamps();
            $table->softDeletes();

            // Foreign keys
            $table->foreign('team_id')->references('id')->on('teams')->onDelete('cascade');
            $table->foreign('tournament_id')->references('id')->on('tournaments')->onDelete('cascade');

            // Indexes for better query performance
            $table->index('team_id');
            $table->index('tournament_id');
            $table->index('won_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teams_tournament_own');
    }
};
