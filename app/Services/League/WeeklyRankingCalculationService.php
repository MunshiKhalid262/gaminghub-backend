<?php

namespace App\Services\League;

use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WeeklyRankingCalculationService
{
    /**
     * Calculate ranking for a single league group
     */
    public function calculateForGroup(LeagueGroup $group): void
    {
        // Prevent recalculation
        $alreadyCalculated = LeagueGroupUser::where('league_group_id', $group->id)
            ->whereNotNull('final_rank')
            ->exists();

        if ($alreadyCalculated) {
            Log::info("Weekly ranking already calculated for group {$group->id}");
            return;
        }

        $rule = $group->league->rule;

        if (!$rule) {
            throw new \Exception("League rule missing for league {$group->league_id}");
        }

        $weekStart = Carbon::parse($group->week_start)->startOfDay();
        $weekEnd   = Carbon::parse($group->week_end)->endOfDay();

        Log::info("Calculating weekly ranking for group {$group->id}");

        DB::transaction(function () use ($group, $rule, $weekStart, $weekEnd) {

            // Fetch group users
            $groupUsers = LeagueGroupUser::where('league_group_id', $group->id)->get();

            if ($groupUsers->isEmpty()) {
                Log::warning("No users found in league group {$group->id}");
                return;
            }

            // Aggregate weekly XP per user
            $weeklyPoints = DB::table('reward_points_history')
                ->select('user_id', DB::raw('SUM(points) as total_points'))
                ->where('status', 'active')
                ->whereBetween('created_at', [$weekStart, $weekEnd])
                ->whereIn('user_id', $groupUsers->pluck('user_id'))
                ->groupBy('user_id')
                ->pluck('total_points', 'user_id');

            // Attach points to group users
            foreach ($groupUsers as $groupUser) {
                $groupUser->weekly_points = (int) ($weeklyPoints[$groupUser->user_id] ?? 0);
            }

            // Sort users by points DESC, tie-breaker user_id ASC
            $sortedUsers = $groupUsers
                ->sortBy([
                    ['weekly_points', 'desc'],
                    ['user_id', 'asc'],
                ])
                ->values();

            // Assign ranks
            $rank = 1;
            foreach ($sortedUsers as $groupUser) {
                $groupUser->final_rank = $rank++;
            }

            // Promotion / demotion logic
            foreach ($sortedUsers as $groupUser) {
                $groupUser->status = 'stayed';

                // Promotion
                if ($groupUser->final_rank <= $rule->promote_count) {
                    $groupUser->status = 'promoted';
                }

                // Demotion
                if (
                    $groupUser->final_rank >
                    (count($sortedUsers) - $rule->demote_count)
                ) {
                    Log::info(
                        "User {$groupUser->user_id} demoted due to rank {$groupUser->final_rank} and only top {$rule->demote_count} users been promoted"
                    );
                    $groupUser->status = 'demoted';
                }

                // Minimum weekly points check (optional hard rule)
                if (
                    $rule->min_weekly_points > 0 &&
                    $this->getUserLifetimeXp($groupUser->user_id) < $rule->min_weekly_points
                ) {
                    $groupUser->status = 'stayed';
                }

                Log::info(
                    "User {$groupUser->user_id} final rank: {$groupUser->final_rank}, status: {$groupUser->status}"
                );

                $groupUser->save();
            }

            // Mark group as completed
            $group->update([
                'status' => 'completed',
            ]);
        });

        Log::info("Weekly ranking calculation completed for group {$group->id}");
    }

    // get liftime XP for user
    protected function getUserLifetimeXp($userId): int
    {
        return DB::table('reward_points_history')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->sum('points');
    }

    /**
     * Calculate rankings for all completed weekly groups
     */
    public function calculateForAllCompletedWeeks(): void
    {
        $groups = LeagueGroup::where('status', 'active')
            ->where('week_end', '<', now()->toDateString())
            ->with('league.rule')
            ->get();

        foreach ($groups as $group) {
            $this->calculateForGroup($group);
        }
    }
}
