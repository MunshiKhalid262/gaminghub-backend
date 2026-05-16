<?php

return [
    'force_week' => env('LEAGUE_FORCE_WEEK', false),
    'ranking_type' => env('LEAGUE_RANKING_TYPE', 'sequential'),
    'league_leaderboard_cycle' => env('LEAGUE_LEADERBOARD_CYCLE', 'weekly'),
    'league_force_current_period' => env('LEAGUE_FORCE_CURRENT_PERIOD', false),
];
