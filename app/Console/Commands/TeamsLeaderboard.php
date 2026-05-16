<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\Team;
use App\Models\TeamsScoreHistory;

class TeamsLeaderboard extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'teams:leaderboard';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Calculate and cache teams leaderboard based on points (top 50 teams)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🏆 Calculating teams leaderboard...');

        try {
            // Calculate total points for each team from active score history
            // Points = sum of points_left for 'earn' type minus points_used for 'redeem' type (only active records)
            $teamsWithPoints = DB::table('teams_score_history')
                ->select(
                    'teams_score_history.team_id',
                    'teams.team_name',
                    'teams.slug',
                    'teams.icon',
                    DB::raw('
                        COALESCE(SUM(
                            CASE 
                                WHEN teams_score_history.type = "earn" AND teams_score_history.status = "active" 
                                THEN teams_score_history.points_left 
                                WHEN teams_score_history.type = "redeem" AND teams_score_history.status = "active" 
                                THEN -teams_score_history.points_used 
                                ELSE 0 
                            END
                        ), 0) as total_points
                    ')
                )
                ->join('teams', 'teams_score_history.team_id', '=', 'teams.id')
                ->whereNull('teams.deleted_at')
                ->groupBy('teams_score_history.team_id', 'teams.team_name', 'teams.slug', 'teams.icon')
                ->get();

            // If no points history, include all teams with 0 points
            $allTeams = Team::whereNull('deleted_at')
                ->select('id', 'team_name', 'slug', 'icon')
                ->get()
                ->keyBy('id');

            // Merge teams with points and teams without points
            $allTeamsData = [];
            foreach ($allTeams as $team) {
                $teamPoints = $teamsWithPoints->firstWhere('team_id', $team->id);
                $allTeamsData[] = [
                    'team_id' => $team->id,
                    'team_name' => $team->team_name,
                    'slug' => $team->slug,
                    'icon' => $team->icon,
                    'total_points' => $teamPoints ? (int)$teamPoints->total_points : 0,
                ];
            }

            // Sort by points (descending), then by team_name (ascending) for tie-breaking
            usort($allTeamsData, function ($a, $b) {
                // First sort by points (descending)
                if ($b['total_points'] !== $a['total_points']) {
                    return $b['total_points'] <=> $a['total_points'];
                }
                // If points are equal, sort alphabetically by team_name (ascending)
                return strcasecmp($a['team_name'], $b['team_name']);
            });

            // Get top 50 teams
            $top50Teams = array_slice($allTeamsData, 0, 50);

            // Add rank to each team
            $rankedTeams = [];
            $currentRank = 1;
            $previousPoints = null;
            $rankCounter = 0;

            foreach ($top50Teams as $index => $team) {
                $rankCounter++;

                // If points are different from previous team, update rank
                if ($previousPoints !== null && $team['total_points'] !== $previousPoints) {
                    $currentRank = $rankCounter;
                } elseif ($previousPoints === null) {
                    $currentRank = 1;
                }

                $rankedTeams[] = [
                    'rank' => $currentRank,
                    'team_id' => $team['team_id'],
                    'team_name' => $team['team_name'],
                    'slug' => $team['slug'],
                    'icon' => $team['icon'],
                    'total_points' => $team['total_points'],
                ];

                $previousPoints = $team['total_points'];
            }

            // Store in cache (no expiration - permanent until manually cleared)
            $cacheKey = 'teams_leaderboard_top_50';
            Cache::forever($cacheKey, $rankedTeams);

            $this->info("✅ Successfully calculated and cached leaderboard for " . count($rankedTeams) . " teams");
            $this->info("📊 Top 5 teams:");

            foreach (array_slice($rankedTeams, 0, 5) as $team) {
                $this->line("   {$team['rank']}. {$team['team_name']} - {$team['total_points']} points");
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->error("❌ Error calculating leaderboard: " . $e->getMessage());
            $this->error($e->getTraceAsString());
            return Command::FAILURE;
        }
    }
}
