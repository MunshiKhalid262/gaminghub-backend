<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Team;
use App\Models\TeamTrophyOwn;
use Illuminate\Support\Str;

class TeamTrophyOwnSeeder extends Seeder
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

        // Generate records - at least 40, or 2-3 per team if more teams exist
        $recordsToCreate = max(40, $teams->count() * rand(2, 3));

        // Trophy names (various types of trophies)
        $trophyNames = [
            'Championship Trophy',
            'League Winner',
            'Season Champion',
            'Grand Prix Winner',
            'World Cup',
            'Regional Championship',
            'Elite Tournament Trophy',
            'Master League Trophy',
            'Pro Series Champion',
            'Elite Division Winner',
            'Premier League Trophy',
            'International Championship',
            'National Championship',
            'Continental Cup',
            'Super Cup',
            'Golden Trophy',
            'Silver Trophy',
            'Bronze Trophy',
            'Platinum Trophy',
            'Diamond Trophy',
        ];

        // Trophy sources
        $sources = [
            'tournament',
            'league',
            'championship',
            'championship_series',
            'world_cup',
            'regional',
            'national',
            'international',
            'season',
            'special_event',
        ];

        // Trophy descriptions
        $descriptions = [
            'Awarded for outstanding performance in the competition.',
            'Recognized as the best team in the tournament.',
            'Achieved through exceptional teamwork and strategy.',
            'Won through consistent performance throughout the season.',
            'Awarded for dominating the competition.',
            'Recognized for excellence in competitive gaming.',
            'Achieved through dedication and hard work.',
            'Won by demonstrating superior skills and tactics.',
        ];

        $this->command->info("Creating {$recordsToCreate} records for teams trophy wins...");

        for ($i = 0; $i < $recordsToCreate; $i++) {
            $team = $teams->random();

            // Random trophy name
            $trophyName = $trophyNames[array_rand($trophyNames)];

            // Random source
            $source = $sources[array_rand($sources)];

            // Random description (70% chance)
            $description = rand(1, 10) <= 7 
                ? $descriptions[array_rand($descriptions)]
                : null;

            // Won date - random date in the past 3 years (0 to 1095 days ago)
            $daysAgo = rand(0, 1095);
            $wonDate = date('Y-m-d', strtotime("-{$daysAgo} days"));

            // Notes (optional, 25% chance)
            $noteTemplates = [
                'Memorable victory for the team.',
                'Historic achievement in competitive gaming.',
                'Outstanding performance recognized by all.',
                'Team effort resulted in this prestigious award.',
                'Hard work and dedication paid off.',
                'Remarkable achievement in the tournament.',
                'Well-earned recognition for excellence.',
                'Significant milestone for the team.',
            ];
            $notes = rand(1, 10) <= 2.5 
                ? $noteTemplates[array_rand($noteTemplates)]
                : null;

            // Generate a unique trophy_id (UUID)
            $trophyId = (string) Str::uuid();

            TeamTrophyOwn::create([
                'id' => (string) Str::uuid(),
                'team_id' => $team->id,
                'trophy_id' => $trophyId,
                'won_date' => $wonDate,
                'trophy_name' => $trophyName,
                'description' => $description,
                'source' => $source,
                'notes' => $notes,
            ]);
        }

        $this->command->info("Successfully created {$recordsToCreate} team trophy win records!");
    }
}
