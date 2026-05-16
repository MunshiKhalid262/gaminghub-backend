<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\Internal\CronTriggerController;

Route::prefix('internal/cron')
    ->middleware([
        'auth.cron',
    ])
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | LEADERBOARD
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/leaderboard-sync',
            [
                CronTriggerController::class,
                'leaderboardSync',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | LEAGUE
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/league-generate-groups',
            [
                CronTriggerController::class,
                'leagueGenerateGroups',
            ]
        );

        Route::post(
            '/league-sync-points',
            [
                CronTriggerController::class,
                'leagueSyncPoints',
            ]
        );

        Route::post(
            '/league-calculate-rank',
            [
                CronTriggerController::class,
                'leagueCalculateRank',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | STREAMS
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/streams-check',
            [
                CronTriggerController::class,
                'streamsCheck',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | ACHIEVEMENTS
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/achievements-backfill',
            [
                CronTriggerController::class,
                'achievementsBackfill',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | USER FIXES
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/fix-user-levels',
            [
                CronTriggerController::class,
                'fixUserLevels',
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | LOGS
        |--------------------------------------------------------------------------
        */

        Route::post(
            '/logs-archive',
            [
                CronTriggerController::class,
                'logsArchive',
            ]
        );
    });
