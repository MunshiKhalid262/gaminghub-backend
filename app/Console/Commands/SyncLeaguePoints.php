<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\LeagueGroup;
use App\Models\LeagueSeason;
use Carbon\Carbon;

class SyncLeaguePoints extends Command
{
    protected $signature = 'league:sync-points';

    protected $description = 'Sync leaderboard XP points into active league season groups';

    public function handle(): int
    {
        Log::info('League points sync started');

        /*
        |--------------------------------------------------------------------------
        | Get active running seasons
        |--------------------------------------------------------------------------
        */

        $seasons = LeagueSeason::query()
            ->where('status', 'active')
            ->where('is_active', true)
            ->where('start_at', '<=', now())
            ->where('end_at', '>=', now())
            ->get();

        if ($seasons->isEmpty()) {

            Log::info(
                'No active seasons found for points sync'
            );

            return Command::SUCCESS;
        }

        foreach ($seasons as $season) {

            /*
            |--------------------------------------------------------------------------
            | Skip if season is ending right now
            |--------------------------------------------------------------------------
            */

            if ($this->shouldSkipSync($season)) {

                Log::warning(
                    'Season sync skipped during finalization window',
                    [
                        'season_id' => $season->id,
                        'type' => $season->type,
                    ]
                );

                continue;
            }

            $this->syncSeason($season);
        }

        Log::info('League points sync completed');

        return Command::SUCCESS;
    }

    protected function syncSeason(
        LeagueSeason $season
    ): void {

        Log::info(
            'Syncing season points',
            [
                'season_id' => $season->id,
                'type' => $season->type,
            ]
        );

        LeagueGroup::query()
            ->with('users')
            ->where('season_id', $season->id)
            ->where('status', 'active')
            ->chunkById(20, function ($groups) use ($season) {

                foreach ($groups as $group) {

                    try {

                        $this->syncGroupPoints(
                            $group,
                            $season
                        );

                    } catch (\Throwable $e) {

                        Log::error(
                            'League group points sync failed',
                            [
                                'group_id' => $group->id,
                                'season_id' => $season->id,
                                'error' => $e->getMessage(),
                            ]
                        );
                    }
                }
            });
    }

    protected function syncGroupPoints(
        LeagueGroup $group,
        LeagueSeason $season
    ): void {

        /*
        |--------------------------------------------------------------------------
        | Keeping old DB columns for compatibility
        |--------------------------------------------------------------------------
        */

        $periodStart = Carbon::parse(
            $season->start_at
        )->startOfDay();

        $periodEnd = Carbon::parse(
            $season->end_at
        )->endOfDay();

        foreach ($group->users as $groupUser) {

            $xp = DB::table('reward_points_history')
                ->where('user_id', $groupUser->user_id)
                ->whereBetween(
                    'created_at',
                    [$periodStart, $periodEnd]
                )
                ->where('status', 'active')
                ->sum('points_left');

            $groupUser->update([

                // old column kept temporarily
                'weekly_points' => $xp,
            ]);
        }

        Log::info(
            'League group points synced',
            [
                'group_id' => $group->id,
                'season_id' => $season->id,
            ]
        );
    }

    protected function shouldSkipSync(
        LeagueSeason $season
    ): bool {

        /*
        |--------------------------------------------------------------------------
        | Avoid sync conflict during finalization
        |--------------------------------------------------------------------------
        */

        $endAt = Carbon::parse(
            $season->end_at
        );

        return now()->format('Y-m-d H') ===
            $endAt->format('Y-m-d H');
    }
}
