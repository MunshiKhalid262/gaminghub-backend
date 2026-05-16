<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

class BackfillLeagueSeasons extends Command
{
    protected $signature = 'league:backfill-seasons';

    protected $description = 'Backfill existing league data into league seasons';

    public function handle()
    {
        DB::transaction(function () {

            /*
            |--------------------------------------------------------------------------
            | Check if seasons already exist
            |--------------------------------------------------------------------------
            */
            if (DB::table('league_seasons')->exists()) {
                $this->warn('League seasons already exist. Backfill skipped.');
                return self::SUCCESS;
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 1
            | Create seasons for old weekly data
            |--------------------------------------------------------------------------
            */

            $weeklyPeriods = DB::table('league_groups')
                ->whereNull('season_id')
                ->where('season_type', 'weekly')
                ->select(
                    'week_start',
                    'week_end'
                )
                ->distinct()
                ->get();

            foreach ($weeklyPeriods as $period) {

                $existingSeason = DB::table('league_seasons')
                    ->where('type', 'weekly')
                    ->whereDate('start_at', $period->week_start)
                    ->whereDate('end_at', $period->week_end)
                    ->first();

                if ($existingSeason) {
                    $seasonId = $existingSeason->id;
                } else {

                    $seasonId = (string) Str::uuid();

                    DB::table('league_seasons')->insert([
                        'id' => $seasonId,

                        'name' => 'Weekly Season - ' .
                            Carbon::parse($period->week_start)
                            ->format('d M Y'),

                        'type' => 'weekly',

                        'start_at' => $period->week_start,
                        'end_at' => $period->week_end,

                        'auto_reset' => true,

                        'status' => 'closed',
                        'is_active' => false,

                        'activated_at' => $period->week_start,
                        'closed_at' => now(),

                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $this->info(
                        "Created weekly season: {$seasonId}"
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Attach season to league groups
                |--------------------------------------------------------------------------
                */

                DB::table('league_groups')
                    ->whereNull('season_id')
                    ->where('season_type', 'weekly')
                    ->whereDate('week_start', $period->week_start)
                    ->whereDate('week_end', $period->week_end)
                    ->update([
                        'season_id' => $seasonId,
                    ]);


                /* Attach group users to season */
                $groupIds = DB::table('league_groups')
                    ->whereNull('season_id')
                    ->where('season_type', 'weekly')
                    ->whereDate('week_start', $period->week_start)
                    ->whereDate('week_end', $period->week_end)
                    ->pluck('id');

                DB::table('league_group_users')
                    ->whereNull('season_id')
                    ->whereIn('league_group_id', $groupIds)
                    ->update([
                        'season_id' => $seasonId,
                    ]);

                $this->info(
                    "Attached weekly season to groups"
                );

                /*
                |--------------------------------------------------------------------------
                | Attach season to histories
                |--------------------------------------------------------------------------
                */

                DB::table('user_league_histories')
                    ->whereNull('season_id')
                    ->whereDate('week_start', $period->week_start)
                    ->whereDate('week_end', $period->week_end)
                    ->update([
                        'season_id' => $seasonId,
                    ]);

                $this->info(
                    "Attached weekly season to groups/history"
                );
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 2
            | Create active monthly season
            |--------------------------------------------------------------------------
            */

            $monthlyStart = now()->startOfMonth();
            $monthlyEnd = now()->endOfMonth();

            $monthlySeason = DB::table('league_seasons')
                ->where('type', 'monthly')
                ->where('is_active', true)
                ->whereDate('start_at', $monthlyStart)
                ->whereDate('end_at', $monthlyEnd)
                ->first();

            if (!$monthlySeason) {

                $monthlySeasonId = (string) Str::uuid();

                DB::table('league_seasons')->insert([
                    'id' => $monthlySeasonId,

                    'name' => 'Monthly Season - ' .
                        $monthlyStart->format('F Y'),

                    'type' => 'monthly',

                    'start_at' => $monthlyStart,
                    'end_at' => $monthlyEnd,

                    'auto_reset' => true,

                    'status' => 'active',
                    'is_active' => true,

                    'activated_at' => now(),

                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->info(
                    "Created active monthly season"
                );
            } else {

                $monthlySeasonId = $monthlySeason->id;
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 3
            | Attach monthly season to groups
            |--------------------------------------------------------------------------
            */

            DB::table('league_groups')
                ->whereNull('season_id')
                ->where('season_type', 'monthly')
                ->whereDate('week_start', '>=', $monthlyStart)
                ->whereDate('week_end', '<=', $monthlyEnd)
                ->update([
                    'season_id' => $monthlySeasonId,
                ]);

            /* Attach group users to season */
            $groupIds = DB::table('league_groups')
                ->whereNull('season_id')
                ->where('season_type', 'monthly')
                ->whereDate('week_start', '>=', $monthlyStart)
                ->whereDate('week_end', '<=', $monthlyEnd)
                ->pluck('id');

            DB::table('league_group_users')
                ->whereNull('season_id')
                ->whereIn('league_group_id', $groupIds)
                ->update([
                    'season_id' => $monthlySeasonId,
                ]);

            $this->info(
                "Attached monthly season to groups"
            );

            /*
            |--------------------------------------------------------------------------
            | STEP 5
            | Attach monthly season to histories
            |--------------------------------------------------------------------------
            */

            DB::table('user_league_histories')
                ->whereNull('season_id')
                ->whereDate('week_start', '>=', $monthlyStart)
                ->whereDate('week_end', '<=', $monthlyEnd)
                ->update([
                    'season_id' => $monthlySeasonId,
                ]);

            $this->info(
                "Attached monthly season to groups/history"
            );
        });

        $this->info(
            'League season backfill completed successfully.'
        );

        return self::SUCCESS;
    }
}
