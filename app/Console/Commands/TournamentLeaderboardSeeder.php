<?php

namespace App\Console\Commands;

use App\Models\SoloTournamentPoints;
use App\Models\TeamTournamentPoints;
use App\Models\Tournament;
use App\Models\User;
use App\Models\Team;
use App\Models\SoloTournamentRegistration;
use App\Models\TeamsTournamentRegistration;
use Illuminate\Console\Command;

class TournamentLeaderboardSeeder extends Command
{
    protected $signature = 'tournament:leaderboard-seed
                            {--min=10 : Minimum random points per user/team per tournament}
                            {--max=500 : Maximum random points per user/team per tournament}
                            {--only-registered : Only seed for users/teams registered in each tournament (default)}
                            {--all : Seed for all users / all teams in each tournament}';

    protected $description = 'Seed random points per user (solo) and per team (teams) in tournament leaderboard tables';

    public function handle(): int
    {
        $minPoints = (int) $this->option('min');
        $maxPoints = (int) $this->option('max');
        $onlyRegistered = !$this->option('all');

        if ($minPoints < 0 || $maxPoints < $minPoints) {
            $this->error('Invalid --min/--max. Use e.g. --min=10 --max=500.');
            return self::FAILURE;
        }

        $this->seedSoloTournaments($minPoints, $maxPoints, $onlyRegistered);
        $this->seedTeamTournaments($minPoints, $maxPoints, $onlyRegistered);

        $this->info('Tournament leaderboard seeding finished.');
        return self::SUCCESS;
    }

    protected function seedSoloTournaments(int $minPoints, int $maxPoints, bool $onlyRegistered): void
    {
        $tournaments = Tournament::where(function ($q) {
            $q->where('is_for_teams', false)->orWhereNull('is_for_teams');
        })->get();

        if ($tournaments->isEmpty()) {
            $this->line('No solo tournaments found.');
            return;
        }

        $this->info('Seeding solo tournaments: ' . $tournaments->count());

        $total = 0;
        foreach ($tournaments as $tournament) {
            $users = $onlyRegistered
                ? User::whereIn('id', SoloTournamentRegistration::where('tournament_id', $tournament->id)->pluck('user_id'))->get()
                : User::all();
            $total += $users->count();
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach ($tournaments as $tournament) {
            $users = $onlyRegistered
                ? User::whereIn('id', SoloTournamentRegistration::where('tournament_id', $tournament->id)->pluck('user_id'))->get()
                : User::all();

            foreach ($users as $user) {
                $points = random_int($minPoints, $maxPoints);
                $playerName = $user->name ?? $user->username ?? 'Player';
                SoloTournamentPoints::updateOrCreate(
                    [
                        'tournament_id' => $tournament->id,
                        'player_id' => $user->id,
                    ],
                    [
                        'player_name' => $playerName,
                        'points' => $points,
                    ]
                );
                $bar->advance();
            }
        }

        $bar->finish();
        $this->newLine();
    }

    protected function seedTeamTournaments(int $minPoints, int $maxPoints, bool $onlyRegistered): void
    {
        $tournaments = Tournament::where('is_for_teams', true)->get();

        if ($tournaments->isEmpty()) {
            $this->line('No team tournaments found.');
            return;
        }

        $this->info('Seeding team tournaments: ' . $tournaments->count());

        $total = 0;
        foreach ($tournaments as $tournament) {
            $teams = $onlyRegistered
                ? Team::whereIn('id', TeamsTournamentRegistration::where('tournament_id', $tournament->id)->pluck('team_id'))->get()
                : Team::all();
            $total += $teams->count();
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach ($tournaments as $tournament) {
            $teams = $onlyRegistered
                ? Team::whereIn('id', TeamsTournamentRegistration::where('tournament_id', $tournament->id)->pluck('team_id'))->get()
                : Team::all();

            foreach ($teams as $team) {
                $points = random_int($minPoints, $maxPoints);
                TeamTournamentPoints::updateOrCreate(
                    [
                        'tournament_id' => $tournament->id,
                        'team_id' => $team->id,
                    ],
                    [
                        'team_name' => $team->team_name ?? 'Team',
                        'points' => $points,
                    ]
                );
                $bar->advance();
            }
        }

        $bar->finish();
        $this->newLine();
    }
}
