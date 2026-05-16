<?php

namespace App\Listeners;

use App\Events\UserRewarded;
use App\Models\League;
use App\Models\User;
use App\Services\League\LeagueAssignmentService;
use App\Services\League\LeagueGroupAssignmentService;
use Illuminate\Support\Facades\Log;

class CheckLeagueEligibility
{
    public function handle(UserRewarded $event): void
    {
        Log::info('Checking league eligibility for user XP event called for userID: ' . $event->userId . ' with points: ' . $event->points);
        $user = User::find($event->userId);

        if (!$user) {
            Log::warning('User not found for league eligibility check for userID: ' . $event->userId);
            return;
        }

        // Already in a league → nothing to do
        if ($user->league_id) {
            Log::info('User already in a league, skipping eligibility check for userID: ' . $event->userId);
            return;
        }

        $entryLeague = League::where('is_active', true)
            ->orderBy('level')
            ->with('rule')
            ->first();

        if (!$entryLeague) {
            Log::warning('No active entry league found for eligibility check');
            return;
        }

        $requiredXp = $entryLeague->rule->min_weekly_points ?? 0;

        $lifetimeXp = $user->rewardPoints()
            ->where('status', 'active')
            ->sum('points');

        if ($lifetimeXp >= $requiredXp) {

            // Assign league
            app(LeagueAssignmentService::class)
                ->assignInitialLeague($user);

            // Assign weekly group
            app(LeagueGroupAssignmentService::class)
                ->assignToCurrentWeek($user);

            Log::info('User assigned to entry league via XP event', [
                'user_id' => $user->id,
                'league'  => $entryLeague->name,
                'xp'      => $lifetimeXp,
            ]);
        }
    }
}
