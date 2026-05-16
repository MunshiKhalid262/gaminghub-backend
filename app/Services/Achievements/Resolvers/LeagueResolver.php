<?php

namespace App\Services\Achievements\Resolvers;

use App\Models\UserLeagueHistory;
use Illuminate\Support\Facades\DB;

class LeagueResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {

            /**
             * Check if user has reached a specific league
             */
            'league_reach' => $this->hasReachedLeague(
                $userId,
                $context['league_id'] ?? null
            ),

            default => null,
        };
    }

    protected function hasReachedLeague(string $userId, ?string $leagueId): ?string
    {
        if (!$leagueId) {
            return null;
        }

        $exists = DB::table('league_group_users')
            ->where('user_id', $userId)
            ->where('league_id', $leagueId)
            ->exists();

        return $exists ? $leagueId : null;
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        if ($actionType !== 'league_reach') {
            return [];
        }

        // Returns multiple rows per user (one per league reached).
        // Flagged with MULTI so the backfill command handles it differently.
        return DB::table('league_group_users')
            ->whereIn('user_id', $userIds)
            ->select('user_id', 'league_id')
            ->get()
            ->groupBy('user_id')
            ->map(fn($rows) => $rows->pluck('league_id')->unique()->values()->toArray())
            ->toArray(); // [user_id => [league_id, league_id, ...]]
    }
}
