<?php

namespace App\Services\League;

use App\Models\League;
use App\Models\LeagueGroupUser;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class LeagueAssignmentService
{
    public function assignInitialLeague(User $user): void
    {
        // Already assigned → do nothing
        if ($user->league_id) {
            return;
        }

        // Entry league = lowest active league (Bronze)
        $entryLeague = League::where('is_active', true)
            ->orderBy('level')
            ->first();

        if (! $entryLeague || ! $entryLeague->rule) {
            throw new \Exception('No active entry league or rules found');
        }

        // get user's lifetime points
        $lifetimePoints = $this->getUserLifetimeXp($user);
        // Check minimum weekly points requirement
        if ($lifetimePoints < ($entryLeague->rule->min_weekly_points ?? 0)) {
            Log::info(
                "User {$user->id} skipped initial league assignment. Lifetime XP: {$lifetimePoints}"
            );
            return;
        }

        // Assign only the league snapshot
        $user->update([
            'league_id' => $entryLeague->id,
        ]);

        Log::info(
            'Initial league assigned to user ' .
                $user->id .
                ' as ' .
                $entryLeague->name
        );
    }

    private function getUserLifetimeXp(User $user): int
    {
        return (int) $user->rewardPoints()
            ->where('status', 'active')
            ->sum('points');
    }
}
