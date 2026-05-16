<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('league_group_users', function (Blueprint $table) {

            $table->dropUnique(
                'league_group_users_league_group_id_user_id_unique'
            );

            $table->unique(
                ['season_id', 'league_group_id', 'user_id'],
                'league_group_users_season_group_user_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('league_group_users', function (Blueprint $table) {

            $table->dropUnique(
                'league_group_users_season_group_user_unique'
            );

            $table->unique(
                ['league_group_id', 'user_id'],
                'league_group_users_league_group_id_user_id_unique'
            );
        });
    }
};
