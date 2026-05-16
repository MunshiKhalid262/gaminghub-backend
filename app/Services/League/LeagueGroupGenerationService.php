<?php

namespace App\Services\League;

use App\Models\League;
use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use App\Models\LeagueSeason;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LeagueGroupGenerationService
{
    public function generateGroups(): void
    {
        $activeSeasons = LeagueSeason::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->where('start_at', '<=', now())
            ->where('end_at', '>=', now())
            ->orderBy('start_at')
            ->get();

        if ($activeSeasons->isEmpty()) {

            Log::warning(
                __METHOD__ . ': No active seasons found'
            );

            return;
        }

        foreach ($activeSeasons as $season) {

            Log::info(
                __METHOD__ . ': Processing season',
                [
                    'season_id' => $season->id,
                    'type' => $season->type,
                    'start_at' => $season->start_at,
                    'end_at' => $season->end_at,
                ]
            );

            DB::transaction(function () use ($season) {

                $leagues = League::query()
                    ->where('is_active', true)
                    ->with('rule')
                    ->orderBy('level')
                    ->get();

                foreach ($leagues as $league) {

                    $this->generateGroupsForLeague(
                        $league,
                        $season
                    );
                }
            });
        }

        Log::info(
            __METHOD__ . ': League group generation completed'
        );
    }

    private function generateGroupsForLeague(
        League $league,
        LeagueSeason $season
    ): void {

        if (!$league->rule) {

            Log::warning(
                __METHOD__ . ': League rule missing',
                [
                    'league_id' => $league->id
                ]
            );

            return;
        }

        $groupSize = (int) $league->rule->group_size;

        /*
        |--------------------------------------------------------------------------
        | STEP 1
        | Get eligible users
        |--------------------------------------------------------------------------
        */

        $allUsers = User::query()
            ->where('league_id', $league->id)
            ->where('is_guest', false)
            ->orderBy('id')
            ->get();

        if ($allUsers->isEmpty()) {

            Log::info(
                __METHOD__ . ': No users found',
                [
                    'league_id' => $league->id
                ]
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | STEP 2
        | Find already assigned users for THIS season only
        |--------------------------------------------------------------------------
        */

        $assignedUserIds = LeagueGroupUser::query()
            ->where('league_id', $league->id)
            ->where('season_id', $season->id)
            ->pluck('user_id')
            ->toArray();

        /*
        |--------------------------------------------------------------------------
        | STEP 3
        | Get remaining users
        |--------------------------------------------------------------------------
        */

        $users = $allUsers
            ->whereNotIn('id', $assignedUserIds)
            ->values();

        if ($users->isEmpty()) {

            Log::info(
                __METHOD__ . ': All users already assigned',
                [
                    'league_id' => $league->id,
                    'season_id' => $season->id,
                ]
            );

            return;
        }

        /*
        |--------------------------------------------------------------------------
        | STEP 4
        | Existing groups for this season + league
        |--------------------------------------------------------------------------
        */

        $existingGroups = LeagueGroup::query()
            ->where('league_id', $league->id)
            ->where('season_id', $season->id)
            ->orderBy('created_at')
            ->get();

        $groupIndex = 0;

        $chunks = $users->chunk($groupSize);

        foreach ($chunks as $chunk) {

            /*
            |--------------------------------------------------------------------------
            | Reuse existing group or create new
            |--------------------------------------------------------------------------
            */

            if (isset($existingGroups[$groupIndex])) {

                $group = $existingGroups[$groupIndex];
            } else {

                $group = LeagueGroup::create([
                    'id' => Str::uuid(),

                    'season_id' => $season->id,

                    'league_id' => $league->id,

                    'season_type' => $season->type,

                    'week_start' => Carbon::parse($season->start_at)
                        ->toDateString(),

                    'week_end' => Carbon::parse($season->end_at)
                        ->toDateString(),

                    'max_users' => $groupSize,

                    'status' => 'active',
                ]);

                Log::info(
                    __METHOD__ . ': Created group',
                    [
                        'group_id' => $group->id,
                        'league_id' => $league->id,
                        'season_id' => $season->id,
                    ]
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Attach users
            |--------------------------------------------------------------------------
            */

            foreach ($chunk as $user) {

                $alreadyExists = LeagueGroupUser::query()
                    ->where('season_id', $season->id)
                    ->where('user_id', $user->id)
                    ->exists();

                if ($alreadyExists) {
                    continue;
                }

                LeagueGroupUser::create([
                    'id' => Str::uuid(),

                    'season_id' => $season->id,

                    'league_group_id' => $group->id,

                    'league_id' => $league->id,

                    'user_id' => $user->id,

                    'weekly_points' => 0,
                ]);
            }

            $groupIndex++;
        }

        Log::info(
            __METHOD__ . ': Users assigned successfully',
            [
                'league_id' => $league->id,
                'season_id' => $season->id,
                'assigned_users_count' => count($users),
            ]
        );
    }
}
