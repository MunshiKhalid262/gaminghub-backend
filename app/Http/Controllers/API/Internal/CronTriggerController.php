<?php

namespace App\Http\Controllers\API\Internal;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use App\Http\Controllers\Controller;

class CronTriggerController extends Controller
{
    public function leaderboardSync(): JsonResponse
    {
        Artisan::call('leaderboard:sync');

        return response()->json([
            'success' => true,
            'command' => 'leaderboard:sync',
        ]);
    }

    public function leagueGenerateGroups(): JsonResponse
    {
        Artisan::call('league:generate-groups');

        return response()->json([
            'success' => true,
            'command' => 'league:generate-groups',
        ]);
    }

    public function leagueSyncPoints(): JsonResponse
    {
        Artisan::call('league:sync-points');

        return response()->json([
            'success' => true,
            'command' => 'league:sync-points',
        ]);
    }

    public function leagueCalculateRank(): JsonResponse
    {
        Artisan::call('league:calculate-rank');

        return response()->json([
            'success' => true,
            'command' => 'league:calculate-rank',
        ]);
    }

    public function streamsCheck(): JsonResponse
    {
        Artisan::call('streams:check');

        return response()->json([
            'success' => true,
            'command' => 'streams:check',
        ]);
    }

    public function achievementsBackfill(): JsonResponse
    {
        Artisan::call('achievements:backfill');

        return response()->json([
            'success' => true,
            'command' => 'achievements:backfill',
        ]);
    }

    public function fixUserLevels(): JsonResponse
    {
        Artisan::call('fix:user-levels');

        return response()->json([
            'success' => true,
            'command' => 'fix:user-levels',
        ]);
    }

    public function logsArchive(): JsonResponse
    {
        Artisan::call('logs:archive');

        return response()->json([
            'success' => true,
            'command' => 'logs:archive',
        ]);
    }
}
