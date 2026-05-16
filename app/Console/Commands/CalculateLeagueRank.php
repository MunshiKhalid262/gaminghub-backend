<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\League\LeagueFinalizationService;

class CalculateLeagueRank extends Command
{
    protected $signature = 'league:calculate-rank';

    protected $description = 'Finalize league rankings and apply promotion/demotion';

    public function handle(): int
    {
        $cycle = config('league.league_leaderboard_cycle', 'weekly');

        Log::info(ucfirst($cycle) . ' league rank calculation started');

        DB::beginTransaction();

        try {

            app(LeagueFinalizationService::class)->execute();

            DB::commit();

            Log::info(ucfirst($cycle) . ' league rank calculation completed');

            return Command::SUCCESS;

        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(
                ucfirst($cycle) .
                ' league rank calculation failed: ' .
                $e->getMessage()
            );

            return Command::FAILURE;
        }
    }
}
