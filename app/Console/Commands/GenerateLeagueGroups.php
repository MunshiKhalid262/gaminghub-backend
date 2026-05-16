<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\User;
use App\Services\League\LeagueAssignmentService;
use App\Services\League\LeagueGroupGenerationService;

class GenerateLeagueGroups extends Command
{
    protected $signature = 'league:generate-groups';

    protected $description = 'Generate league groups and assign users';

    public function handle(): int
    {
        $cycle = config('league.league_leaderboard_cycle');

        Log::info("{$cycle} league group generation started");

        DB::beginTransaction();

        try {
            $this->executeGeneration();

            DB::commit();

            Log::info("{$cycle} league group generation completed");

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error("{$cycle} league group generation failed: " . $e->getMessage());

            return Command::FAILURE;
        }
    }

    private function executeGeneration(): void
    {
        [$start, $end] = $this->periodWindow();

        Log::info('League preparation started', [
            'cycle' => config('league.league_leaderboard_cycle'),
            'start' => $start,
            'end' => $end,
        ]);

        // STEP 1: Assign initial league
        $usersWithoutLeague = User::whereNull('league_id')->get();

        foreach ($usersWithoutLeague as $user) {
            app(LeagueAssignmentService::class)
                ->assignInitialLeague($user);
        }

        Log::info('Initial league assignment completed');

        // STEP 2: Generate groups
        app(LeagueGroupGenerationService::class)
            ->generateGroups();

        Log::info('League groups generated');
    }

    protected function periodWindow(): array
    {
        $cycle = config('league.league_leaderboard_cycle');
        $force = config('league.league_force_current_period');

        $date = $force
            ? Carbon::now()
            : match ($cycle) {
                'monthly' => Carbon::now()->subMonth(),
                default => Carbon::now()->subWeek(),
            };

        if ($cycle === 'monthly') {
            $start = $date->copy()->startOfMonth();
            $end = $date->copy()->endOfMonth();
        } else {
            $start = $date->copy()->startOfWeek();
            $end = $date->copy()->endOfWeek();
        }

        Log::info('Calculated leaderboard window', [
            'cycle' => $cycle,
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
        ]);

        return [
            $start->toDateString(),
            $end->toDateString(),
        ];
    }
}
