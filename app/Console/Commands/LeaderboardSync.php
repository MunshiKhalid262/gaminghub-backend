<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LeaderboardSync extends Command
{
    protected $signature = 'leaderboard:sync {--date=}';

    protected $description = 'Sync daily leaderboard snapshots';

    public function handle(): int
    {
        $dateOption = $this->option('date');

        if ($dateOption === 'all') {

            $this->syncAllDates();

            return self::SUCCESS;
        }

        $targetDate = $dateOption
            ? Carbon::parse($dateOption, 'UTC')
            : now('UTC');

        $this->syncForDate($targetDate);

        return self::SUCCESS;
    }

    protected function syncAllDates(): void
    {
        $dates = DB::table('reward_points_history')
            ->where('status', 'active')
            ->selectRaw('DATE(created_at) as leaderboard_date')
            ->distinct()
            ->orderBy('leaderboard_date')
            ->pluck('leaderboard_date');

        $this->info(
            'Found ' . count($dates) . ' dates to sync'
        );

        foreach ($dates as $date) {

            $this->syncForDate(
                Carbon::parse($date, 'UTC')
            );
        }

        $this->info(
            'All leaderboard dates synced successfully'
        );
    }

    protected function syncForDate(
        Carbon $targetDate
    ): void {

        $dayStart = $targetDate
            ->copy()
            ->startOfDay();

        $dayEnd = $targetDate
            ->copy()
            ->endOfDay();

        $leaderboardDate = $targetDate
            ->toDateString();

        Log::info(
            'Leaderboard sync started',
            [
                'leaderboard_date' => $leaderboardDate,
            ]
        );

        DB::beginTransaction();

        try {

            /*
            |--------------------------------------------------------------------------
            | DAILY TOTALS
            |--------------------------------------------------------------------------
            */

            $dailyTotals = DB::table('reward_points_history')
                ->select(
                    'user_id',
                    DB::raw('SUM(points_left) as total_points')
                )
                ->where('status', 'active')
                ->whereBetween(
                    'created_at',
                    [$dayStart, $dayEnd]
                )
                ->groupBy('user_id');

            /*
            |--------------------------------------------------------------------------
            | LATEST ACTIVITY
            |--------------------------------------------------------------------------
            */

            $latestSubQuery = DB::table('reward_points_history')
                ->select(
                    'user_id',
                    DB::raw('MAX(created_at) as last_time')
                )
                ->where('status', 'active')
                ->whereBetween(
                    'created_at',
                    [$dayStart, $dayEnd]
                )
                ->groupBy('user_id');

            $latestActivity = DB::table('reward_points_history as rph')
                ->joinSub(
                    $latestSubQuery,
                    'latest',
                    function ($join) {

                        $join->on(
                            'rph.user_id',
                            '=',
                            'latest.user_id'
                        )->on(
                            'rph.created_at',
                            '=',
                            'latest.last_time'
                        );
                    }
                )
                ->select(
                    'rph.user_id',
                    'rph.points as last_earned_points',
                    'rph.type as last_points_type',
                    'rph.created_at as last_activity_time'
                );

            /*
            |--------------------------------------------------------------------------
            | FINAL RANKED RECORDS
            |--------------------------------------------------------------------------
            */

            $records = DB::table(
                DB::raw("({$dailyTotals->toSql()}) as totals")
            )
                ->mergeBindings($dailyTotals)
                ->joinSub(
                    $latestActivity,
                    'activity',
                    'totals.user_id',
                    '=',
                    'activity.user_id'
                )
                ->orderByDesc('total_points')
                ->orderBy('activity.last_activity_time')
                ->get();

            /*
            |--------------------------------------------------------------------------
            | UPSERT PAYLOAD
            |--------------------------------------------------------------------------
            */

            $rows = [];

            $rank = 1;

            $now = now();

            foreach ($records as $record) {

                $rows[] = [
                    'id' => (string) Str::uuid(),

                    'user_id' => $record->user_id,

                    'leaderboard_date' => $leaderboardDate,

                    'total_points' => (int) $record->total_points,

                    'last_earned_points' => (int) $record->last_earned_points,

                    'last_points_type' => $record->last_points_type,

                    'last_activity_time' => $record->last_activity_time,

                    'rank' => $rank++,

                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | UPSERT LEADERBOARD
            |--------------------------------------------------------------------------
            */

            if (!empty($rows)) {

                DB::table('leaderboard')->upsert(
                    $rows,
                    [
                        'user_id',
                        'leaderboard_date',
                    ],
                    [
                        'total_points',
                        'last_earned_points',
                        'last_points_type',
                        'last_activity_time',
                        'rank',
                        'updated_at',
                    ]
                );
            }

            DB::commit();

            Log::info(
                'Leaderboard sync completed',
                [
                    'leaderboard_date' => $leaderboardDate,
                    'users_synced' => count($rows),
                ]
            );

            $this->info(
                "Synced " .
                    count($rows) .
                    " users for {$leaderboardDate}"
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(
                'Leaderboard sync failed',
                [
                    'leaderboard_date' => $leaderboardDate,
                    'error' => $e->getMessage(),
                ]
            );

            $this->error(
                "Failed syncing {$leaderboardDate}"
            );
        }
    }
}
