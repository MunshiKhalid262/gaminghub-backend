<?php

namespace Database\Seeders;

use App\Models\LeagueGroupUser;
use App\Models\RewardPointsHistory;
use App\Models\UserLeagueHistory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ClearLeagueTestDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function () {

            User::where('email', 'like', 'league_test_user%')
                ->chunk(500, function ($users) {

                    $ids = $users->pluck('id');

                    LeagueGroupUser::whereIn('user_id', $ids)->delete();
                    RewardPointsHistory::whereIn('user_id', $ids)->delete();
                    DB::table('league_movement_audits')->whereIn('user_id', $ids)->delete();
                    UserLeagueHistory::whereIn('user_id', $ids)->delete();
                    User::whereIn('id', $ids)->forceDelete();
                });
        });

        echo "Test users removed\n";
    }
}
