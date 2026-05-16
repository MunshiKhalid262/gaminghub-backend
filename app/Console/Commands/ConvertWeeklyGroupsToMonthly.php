<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use App\Services\League\LeagueGroupGenerationService;
use Carbon\Carbon;

class ConvertWeeklyGroupsToMonthly extends Command
{
    protected $signature = 'league:convert-weekly-to-monthly';

    protected $description = 'Convert current weekly leaderboard groups into monthly';

    public function handle(): int
    {
        DB::beginTransaction();

        try {

            $currentWeekStart = Carbon::now()
                ->startOfWeek()
                ->toDateString();

            // STEP 1: delete current weekly groups/users
            $groupIds = LeagueGroup::where('season_type', 'weekly')
                ->where('week_start', $currentWeekStart)
                ->pluck('id');

            LeagueGroupUser::whereIn(
                'league_group_id',
                $groupIds
            )->delete();

            LeagueGroup::whereIn('id', $groupIds)->delete();

            Log::info('Current weekly groups deleted');

            // STEP 2: switch cycle
            // IMPORTANT:
            // manually change ENV before running:
            // LEAGUE_CYCLE=monthly

            // STEP 3: generate monthly groups
            app(LeagueGroupGenerationService::class)
                ->generateGroups();

            Log::info('Monthly groups generated');

            DB::commit();

            return Command::SUCCESS;

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
