<?php

// app/Services/Achievements/AchievementUnlockService.php

namespace App\Services\Achievements;

use App\Models\Achievement;
use App\Models\RewardPointsHistory;
use App\Models\UserAchievement;
use App\Services\Achievements\Resolvers\AchievementResolverInterface;
use App\Services\Achievements\Resolvers\CreatorResolver;
use App\Services\Achievements\Resolvers\PodcastResolver;
use App\Services\Achievements\Resolvers\AuthorResolver;
use App\Services\Achievements\Resolvers\MissionResolver;
use App\Services\Achievements\Resolvers\LeagueResolver;
use App\Services\Achievements\Resolvers\LevelResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AchievementUnlockService
{
    /**
     * Module → Resolver class map.
     * Add a new line here when you add a new module — nothing else changes.
     */
    private array $resolvers = [
        'creator' => CreatorResolver::class,
        'podcast' => PodcastResolver::class,
        'author'  => AuthorResolver::class,
        'mission' => MissionResolver::class,
        'league'  => LeagueResolver::class,
        'level'   => LevelResolver::class,
    ];

    // -------------------------------------------------------------------------
    // PUBLIC API
    // -------------------------------------------------------------------------

    /**
     * Main entry point. Call this after any relevant user action.
     *
     * Examples:
     *   $service->check($userId, 'creator', 'post');
     *   $service->check($userId, 'league', 'league_reach', ['league_id' => $leagueId]);
     *   $service->check($userId, 'level',  'level_reach',  ['level_id'  => $levelId]);
     *
     * @param  string $userId
     * @param  string $module      e.g. 'creator'
     * @param  string $actionType  e.g. 'post'
     * @param  array  $context     optional extra data (league_id, level_id, etc.)
     * @return Achievement[]       newly unlocked achievements (empty array if none)
     */
    public function check(string $userId, string $module, string $actionType, array $context = []): array
    {
        $resolver = $this->resolverFor($module);

        if (!$resolver) {
            Log::warning('[AchievementUnlock] No resolver for module', ['module' => $module]);
            return [];
        }

        // 1. Resolve the current progress value for this user + action
        $currentValue = $resolver->resolve($userId, $actionType, $context);

        if ($currentValue === null) {
            Log::debug('[AchievementUnlock] Resolver returned null', compact('module', 'actionType', 'userId'));
            return [];
        }

        // 2. Fetch all active achievements for this module + action_type
        $candidates = Achievement::forEvent($module, $actionType)->active()->get();

        if ($candidates->isEmpty()) {
            return [];
        }

        // 3. Fetch achievement IDs the user already has (one query, not N)
        $alreadyEarned = UserAchievement::where('user_id', $userId)
            ->whereIn('achievement_id', $candidates->pluck('id'))
            ->pluck('achievement_id')
            ->flip(); // flip for O(1) isset() lookup

        // 4. Filter to achievements that are newly satisfied
        $toUnlock = $candidates->filter(function (Achievement $achievement) use ($currentValue, $alreadyEarned) {
            // Skip already earned
            if (isset($alreadyEarned[$achievement->id])) {
                return false;
            }

            // Evaluate satisfaction
            return $achievement->isRefBased()
                ? $achievement->isSatisfiedByRef((string) $currentValue)
                : $achievement->isSatisfiedByCount((int) $currentValue);
        });

        if ($toUnlock->isEmpty()) {
            return [];
        }

        // 5. Persist all newly unlocked achievements in one transaction
        $unlocked = $this->persistUnlocks($userId, $toUnlock->all());

        Log::info('[AchievementUnlock] Achievements unlocked', [
            'user_id' => $userId,
            'module'  => $module,
            'action'  => $actionType,
            'count'   => count($unlocked),
            'codes'   => array_column($unlocked, 'code'),
        ]);

        return $unlocked;
    }

    // -------------------------------------------------------------------------
    // CONVENIENCE WRAPPERS
    // These make call sites at controllers/listeners even more readable.
    // -------------------------------------------------------------------------

    public function onPost(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'post');
    }

    public function onView(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'view');
    }

    public function onLikeGiven(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'like_given');
    }

    public function onGotLike(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'got_like');
    }

    public function onCommentGiven(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'comment_given');
    }

    public function onGotComment(string $userId, string $module): array
    {
        return $this->check($userId, $module, 'got_comment');
    }

    public function onFollower(string $userId): array
    {
        return $this->check($userId, 'creator', 'follower');
    }

    public function onAwardWin(string $userId): array
    {
        return $this->check($userId, 'creator', 'award_win');
    }

    public function onMissionComplete(string $userId): array
    {
        return $this->check($userId, 'mission', 'mission_complete');
    }

    public function onLeagueReach(string $userId, string $leagueId): array
    {
        return $this->check($userId, 'league', 'league_reach', ['league_id' => $leagueId]);
    }

    public function onLevelReach(string $userId, string $levelId): array
    {
        return $this->check($userId, 'level', 'level_reach', ['level_id' => $levelId]);
    }

    // -------------------------------------------------------------------------
    // PRIVATE HELPERS
    // -------------------------------------------------------------------------

    private function resolverFor(string $module): ?AchievementResolverInterface
    {
        $resolverClass = $this->resolvers[$module] ?? null;

        if (!$resolverClass) {
            return null;
        }

        return app($resolverClass); // resolved via Laravel container — supports injection
    }

    /**
     * Insert all unlocked rows in a single transaction.
     * Uses insertOrIgnore so concurrent requests can't double-unlock.
     *
     * @param  Achievement[] $achievements
     * @return Achievement[]
     */
    private function persistUnlocks(string $userId, array $achievements): array
    {
        $now        = now();
        $totalPoints = array_sum(array_column($achievements, 'points'));

        DB::transaction(function () use ($userId, $achievements, $now, $totalPoints) {

            // 1. Insert user_achievements rows
            $rows = array_map(fn(Achievement $a) => [
                'id'             => \Illuminate\Support\Str::uuid()->toString(),
                'user_id'        => $userId,
                'achievement_id' => $a->id,
                'earned_at'      => $now,
                'created_at'     => $now,
                'updated_at'     => $now,
            ], $achievements);

            UserAchievement::insertOrIgnore($rows);

            if ($totalPoints <= 0) {
                return;
            }

            // 2. Increment users.reward_points atomically
            DB::table('users')
                ->where('id', $userId)
                ->increment('reward_points', $totalPoints);

            // 3. Create one RewardPointsHistory record per achievement
            //    (same pattern as QuestController::updateStatus)
            foreach ($achievements as $achievement) {
                if ($achievement->points <= 0) {
                    continue;
                }

                RewardPointsHistory::create([
                    'user_id'      => $userId,
                    'points'       => $achievement->points,
                    'type'         => 'earn',
                    'points_left'  => $achievement->points,
                    'points_used'  => 0,
                    'status'       => 'active',
                    'source'       => 'achievement',
                    // reference back to the achievement instead of quest_id
                    'source_type'  => Achievement::class,
                    'source_id'    => $achievement->id,
                ]);
            }
        });

        return $achievements;
    }
}
