<?php

namespace App\Services\Achievements\Resolvers;

use Illuminate\Support\Facades\DB;

class LevelResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {

            /**
             * Check if user has reached a specific level
             */
            'level_reach' => $this->hasReachedLevel($userId, $context['level_id'] ?? null),

            default => null,
        };
    }

    protected function hasReachedLevel(string $userId, ?string $levelId): ?string
    {
        if (!$levelId) {
            return null;
        }

        $exists = DB::table('user_level_histories')
            ->where('user_id', $userId)
            ->where('level_id', $levelId)
            ->exists();

        return $exists ? $levelId : null;
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        if ($actionType !== 'level_reach') {
            return [];
        }

        return DB::table('user_level_histories')
            ->whereIn('user_id', $userIds)
            ->select('user_id', 'level_id')
            ->get()
            ->groupBy('user_id')
            ->map(fn($rows) => $rows->pluck('level_id')->toArray())
            ->toArray(); // [user_id => [level_id, level_id, ...]]
    }
}
