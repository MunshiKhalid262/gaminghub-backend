<?php

namespace App\Services\League;

use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use App\Models\LeagueSeason;
use App\Models\UserLeagueHistory;
use Illuminate\Support\Facades\Log;

class LeagueHistoryService
{
    public function store(
        LeagueGroupUser $groupUser,
        LeagueGroup $group,
        LeagueSeason $season,
        int $rank,
        string $status
    ): void {

        UserLeagueHistory::create([

            'user_id' => $groupUser->user_id,

            'league_id' => $group->league_id,

            'league_group_id' => $group->id,

            'season_id' => $season->id,

            /*
            |--------------------------------------------------------------------------
            | Keep old columns temporarily
            |--------------------------------------------------------------------------
            */

            'week_start' => $season->start_at,
            'week_end' => $season->end_at,

            'weekly_points' => $groupUser->weekly_points,

            'final_rank' => $rank,

            'status' => $status,
        ]);

        Log::info(
            "League history stored",
            [
                'user_id' => $groupUser->user_id,
                'season_id' => $season->id,
                'group_id' => $group->id,
            ]
        );
    }
}
