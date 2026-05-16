<?php

namespace App\Services\League;

use App\Models\LeagueGroup;

class RankingCalculationService
{
    public function rank(LeagueGroup $group)
    {
        $rows = $group->users
            ->sortByDesc('weekly_points')
            ->values();

        return app(RankingService::class)
            ->rank(
                $rows,
                'weekly_points',
                config('league.ranking_type')
            );
    }
}
