<?php

namespace App\Services\League;

use App\Models\League;
use App\Models\LeagueGroup;
use App\Models\LeagueSeason;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LeagueFinalizationService
{
    public function __construct(
        protected RankingCalculationService $rankingService,
        protected LeagueMovementService $movementService,
        protected LeagueHistoryService $historyService,
        protected LeagueSeasonService $seasonService
    ) {}

    public function execute(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Get all active expired seasons
        |--------------------------------------------------------------------------
        */

        $seasons = LeagueSeason::query()
            ->where('status', 'active')
            ->where('is_active', true)
            ->where('end_at', '<=', now())
            ->get();

        if ($seasons->isEmpty()) {

            Log::info('No expired active seasons found');

            return;
        }

        foreach ($seasons as $season) {

            $lockKey = "season-finalization-{$season->id}";

            $lock = cache()->lock($lockKey, 600);

            if (!$lock->get()) {

                Log::warning(
                    "Season finalization already running: {$season->id}"
                );

                continue;
            }

            try {

                $this->finalizeSeason($season);

            } finally {

                optional($lock)->release();
            }
        }
    }

    protected function finalizeSeason(
        LeagueSeason $season
    ): void {

        Log::info(
            "Starting season finalization",
            [
                'season_id' => $season->id,
                'type' => $season->type,
            ]
        );

        LeagueGroup::query()
            ->with([
                'league.rule',
                'users.user',
            ])
            ->where('season_id', $season->id)
            ->where('status', 'active')
            ->chunkById(20, function ($groups) use ($season) {

                foreach ($groups as $group) {

                    try {

                        $this->finalizeGroup(
                            $group,
                            $season
                        );

                    } catch (\Throwable $e) {

                        Log::error(
                            'Group finalization failed',
                            [
                                'group_id' => $group->id,
                                'season_id' => $season->id,
                                'error' => $e->getMessage(),
                            ]
                        );
                    }
                }
            });

        /*
        |--------------------------------------------------------------------------
        | Close season
        |--------------------------------------------------------------------------
        */

        $season->update([
            'status' => 'closed',
            'is_active' => false,
            'closed_at' => now(),
        ]);

        Log::info(
            "Season closed",
            [
                'season_id' => $season->id,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Auto reset handling
        |--------------------------------------------------------------------------
        */

        if (
            $season->auto_reset
        ) {

            $this->generateNextSeason($season);
        }
    }

    protected function finalizeGroup(
        LeagueGroup $group,
        LeagueSeason $season
    ): void {

        DB::transaction(function () use (
            $group,
            $season
        ) {

            $updated = LeagueGroup::where('id', $group->id)
                ->where('status', 'active')
                ->update([
                    'status' => 'processing'
                ]);

            if (!$updated) {

                Log::warning(
                    "Group already processing",
                    [
                        'group_id' => $group->id
                    ]
                );

                return;
            }

            $group->refresh();

            $ranking = $this->rankingService
                ->rank($group);

            $totalUsers = $ranking->count();

            if ($totalUsers === 0) {

                $group->update([
                    'status' => 'completed'
                ]);

                return;
            }

            $nextLeague = League::where(
                'level',
                '>',
                $group->league->level
            )
                ->orderBy('level')
                ->first();

            $prevLeague = League::where(
                'level',
                '<',
                $group->league->level
            )
                ->orderByDesc('level')
                ->first();

            $lifetimeMap = DB::table('reward_points_history')
                ->whereIn(
                    'user_id',
                    $ranking->pluck('user_id')
                )
                ->where('status', 'active')
                ->groupBy('user_id')
                ->selectRaw(
                    'user_id, SUM(points) as total'
                )
                ->pluck(
                    'total',
                    'user_id'
                );

            foreach ($ranking->values() as $index => $groupUser) {

                $rank = $groupUser->computed_rank;

                $position = $index + 1;

                $result = $this->movementService->apply(
                    $groupUser,
                    $group->league,
                    $rank,
                    $position,
                    $totalUsers,
                    $nextLeague,
                    $prevLeague,
                    $lifetimeMap[$groupUser->user_id] ?? 0
                );

                $this->historyService->store(
                    $groupUser,
                    $group,
                    $season,
                    $rank,
                    $result['status']
                );

                if ($result['event']) {

                    DB::afterCommit(
                        fn() => event($result['event'])
                    );
                }
            }

            $group->update([
                'status' => 'completed'
            ]);
        });
    }

    protected function generateNextSeason(
        LeagueSeason $season
    ): void {

        /*
        |--------------------------------------------------------------------------
        | Prevent duplicate generation
        |--------------------------------------------------------------------------
        */

        $nextPeriod = $this->seasonService
            ->buildNextPeriod($season);

        $exists = LeagueSeason::query()
            ->where('type', $season->type)
            ->whereDate(
                'start_at',
                $nextPeriod['start_at']
            )
            ->whereDate(
                'end_at',
                $nextPeriod['end_at']
            )
            ->exists();

        if ($exists) {

            Log::warning(
                "Next season already exists"
            );

            return;
        }

        LeagueSeason::create([
            'name' => $season->name,
            'type' => $season->type,

            'start_at' => $nextPeriod['start_at'],
            'end_at' => $nextPeriod['end_at'],

            'status' => 'active',
            'is_active' => true,

            'auto_reset' => $season->auto_reset,

            'activated_at' => now(),
        ]);

        Log::info(
            "Next season generated automatically",
            [
                'previous_season_id' => $season->id,
            ]
        );
    }
}
