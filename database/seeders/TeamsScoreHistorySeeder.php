<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Team;
use App\Models\Quest;
use App\Models\TeamsScoreHistory;
use Illuminate\Support\Str;

class TeamsScoreHistorySeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Get all existing teams
        $teams = Team::all();

        if ($teams->isEmpty()) {
            $this->command->warn('No teams found in the database. Please create teams first.');
            return;
        }

        // Get all quests (optional, for quest_id)
        $quests = Quest::all();

        // Generate at least 50 records
        $recordsToCreate = max(50, $teams->count() * 2); // At least 50, or 2 per team if more teams exist
        $types = ['earn', 'redeem'];
        $statuses = ['active', 'expired', 'revoked'];

        $this->command->info("Creating {$recordsToCreate} records for teams score history...");

        for ($i = 0; $i < $recordsToCreate; $i++) {
            $team = $teams->random();
            $type = $types[array_rand($types)];

            // Points calculation - ensure all values are positive
            $points = rand(10, 500); // Always positive (10-500)

            // if ($type === 'earn') {
            //     // For earn: points_left = points, points_used = 0
            //     $pointsUsed = 0;
            //     $pointsLeft = $points; // All points are left (earned but not used)
            // } else {
            //     // For redeem: points_used should be <= points, points_left = points - points_used
            //     $pointsUsed = rand(10, min($points, 200)); // Ensure pointsUsed <= points
            //     $pointsLeft = 0; // This will always be >= 0
            // }

            // Double check to ensure no negative values
            $points = max(1, $points); // Ensure at least 1
            // $pointsUsed = max(0, $pointsUsed); // Ensure non-negative
            // $pointsLeft = max(0, $pointsLeft); // Ensure non-negative

            // Random quest (nullable)
            $quest = $quests->isNotEmpty() && rand(0, 1) ? $quests->random() : null;

            // Status - mostly active, some expired/revoked
            $status = rand(1, 10) <= 8 ? 'active' : $statuses[array_rand($statuses)];

            TeamsScoreHistory::create([
                'id' => (string) Str::uuid(),
                'team_id' => $team->id,
                'quest_id' => $quest?->id,
                'points' => $points,
                'type' => $type,
                'points_left' => $points,
                'points_used' => 0,
                'status' => $status,
            ]);
        }

        $this->command->info("Successfully created {$recordsToCreate} teams score history records!");
    }
}
