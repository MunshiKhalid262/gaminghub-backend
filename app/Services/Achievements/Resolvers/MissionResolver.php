<?php

// app/Services/Achievements/Resolvers/MissionResolver.php

namespace App\Services\Achievements\Resolvers;

use App\Models\QuestCompletion;
use Illuminate\Support\Facades\DB;

class MissionResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {
            // Count only approved completions
            'mission_complete' => QuestCompletion::where('user_id', $userId)
                ->where('status', 'completed')
                ->count(),
            default => null,
        };
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        return match ($actionType) {

            'mission_complete' => DB::table('quests_completions')
                ->whereIn('user_id', $userIds)
                ->where('status', 'completed')
                ->groupBy('user_id')
                ->select('user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            default => [],
        };
    }
}
