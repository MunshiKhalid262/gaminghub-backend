<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Add indexes on tournament_id, player_name/team_name, points for leaderboard queries.
     */
    public function up(): void
    {
        if (Schema::hasTable('solo_tournament_points')) {
            Schema::table('solo_tournament_points', function (Blueprint $table) {
                $table->index('player_name');
                $table->index('points');
                $table->index(['tournament_id', 'points', 'player_name']);
            });
        }

        if (Schema::hasTable('team_tournament_points')) {
            Schema::table('team_tournament_points', function (Blueprint $table) {
                $table->index('team_name');
                $table->index('points');
                $table->index(['tournament_id', 'points', 'team_name']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('solo_tournament_points')) {
            Schema::table('solo_tournament_points', function (Blueprint $table) {
                $table->dropIndex(['player_name']);
                $table->dropIndex(['points']);
                $table->dropIndex(['tournament_id', 'points', 'player_name']);
            });
        }

        if (Schema::hasTable('team_tournament_points')) {
            Schema::table('team_tournament_points', function (Blueprint $table) {
                $table->dropIndex(['team_name']);
                $table->dropIndex(['points']);
                $table->dropIndex(['tournament_id', 'points', 'team_name']);
            });
        }
    }
};
