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
        Schema::create('team_members_for_tournament', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tournament_id');
            $table->uuid('team_id');
            $table->uuid('member_id'); // user_id from team_members or team_managers
            $table->string('member_type')->default('member'); // 'manager' or 'member'
            $table->timestamps();

            // Foreign keys
            $table->foreign('tournament_id')->references('id')->on('tournaments')->onDelete('cascade');
            $table->foreign('team_id')->references('id')->on('teams')->onDelete('cascade');
            $table->foreign('member_id')->references('id')->on('users')->onDelete('cascade');

            // Indexes for better query performance
            $table->index('tournament_id');
            $table->index('team_id');
            $table->index('member_id');
            
            // Unique constraint to prevent duplicate entries (using shorter name to avoid MySQL 64 char limit)
            $table->unique(['tournament_id', 'team_id', 'member_id'], 'tmft_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_members_for_tournament');
    }
};
