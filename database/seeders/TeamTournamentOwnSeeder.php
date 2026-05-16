<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TeamTournamentOwn;
use Illuminate\Support\Str;

class TeamTournamentOwnSeeder extends Seeder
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

        // Get all tournaments
        $tournaments = Tournament::all();

        if ($tournaments->isEmpty()) {
            $this->command->warn('No tournaments found in the database. Please create tournaments first.');
            return;
        }

        // Generate records - at least 30, or 1-2 per team if more teams exist
        $recordsToCreate = max(30, $teams->count() * rand(1, 2));
        
        // Currencies for prizes
        $currencies = ['USD', 'EUR', 'GBP', 'INR', 'BTC', 'ETH'];
        
        // Positions (1st, 2nd, 3rd, etc.)
        $positions = [1, 2, 3, 4, 5, 6, 7, 8];

        $this->command->info("Creating {$recordsToCreate} records for teams tournament wins...");

        for ($i = 0; $i < $recordsToCreate; $i++) {
            $team = $teams->random();
            $tournament = $tournaments->random();
            
            // Random position (mostly top 3, but some lower positions)
            $position = rand(1, 10) <= 7 
                ? $positions[array_rand([0, 1, 2])] // Top 3 (70% chance)
                : $positions[array_rand($positions)]; // Any position (30% chance)

            // Prize amount based on position (higher position = higher prize)
            $basePrize = match($position) {
                1 => rand(5000, 50000),   // 1st place: $5k - $50k
                2 => rand(2000, 20000),   // 2nd place: $2k - $20k
                3 => rand(1000, 10000),   // 3rd place: $1k - $10k
                default => rand(100, 5000) // Other positions: $100 - $5k
            };

            // Random currency
            $currency = $currencies[array_rand($currencies)];

            // Won date - random date in the past 2 years (0 to 730 days ago)
            $daysAgo = rand(0, 730);
            $wonDate = date('Y-m-d', strtotime("-{$daysAgo} days"));

            // Notes (optional, 30% chance)
            $noteTemplates = [
                'Excellent performance throughout the tournament.',
                'Outstanding teamwork and coordination.',
                'Strategic gameplay led to victory.',
                'Consistent performance in all matches.',
                'Strong individual and team skills displayed.',
                'Well-deserved win after tough competition.',
                'Impressive comeback in the finals.',
                'Dominant performance from start to finish.',
            ];
            $notes = rand(1, 10) <= 3 
                ? $noteTemplates[array_rand($noteTemplates)]
                : null;

            TeamTournamentOwn::create([
                'id' => (string) Str::uuid(),
                'team_id' => $team->id,
                'tournament_id' => $tournament->id,
                'won_date' => $wonDate,
                'position' => $position,
                'prize_amount' => $basePrize,
                'prize_currency' => $currency,
                'notes' => $notes,
            ]);
        }

        $this->command->info("Successfully created {$recordsToCreate} team tournament win records!");
    }
}
