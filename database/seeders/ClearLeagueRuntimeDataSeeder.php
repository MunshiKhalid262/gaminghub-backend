<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ClearLeagueRuntimeDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        // Clear league runtime tables
        DB::table('league_group_users')->truncate();
        DB::table('league_groups')->truncate();
        DB::table('user_league_histories')->truncate();

        // // Optional: if these exist
        // if (DB::getSchemaBuilder()->hasTable('league_promotions')) {
        //     DB::table('league_promotions')->truncate();
        // }

        // if (DB::getSchemaBuilder()->hasTable('league_weekly_rankings')) {
        //     DB::table('league_weekly_rankings')->truncate();
        // }

        // Reset users league assignment
        DB::table('users')->update([
            'league_id' => null,
        ]);

        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->command->info('League runtime data cleared. Leagues & rules preserved.');
    }
}
