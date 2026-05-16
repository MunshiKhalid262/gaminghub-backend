<?php

// app/Services/Achievements/Resolvers/AchievementResolverInterface.php

namespace App\Services\Achievements\Resolvers;

interface AchievementResolverInterface
{
    /**
     * Return the current progress value for this user + action_type.
     *
     * For threshold-based actions  → return int  (e.g. 42 posts)
     * For ref-based actions        → return string (the ref UUID, e.g. league_id)
     */
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null;
}
