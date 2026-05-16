<?php

namespace App\Observers;

use App\Models\User;
use App\Models\Level;
use Illuminate\Support\Facades\Log;
use App\Events\QuestCompletedEvent;
use App\Models\Quest;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\DB;

class UserObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }
    /**
     * Handle the User "created" event.
     * Set user's level_id based on initial reward_points.
     */
    public function created(User $user): void
    {
        $this->updateUserLevel($user);
    }

    /**
     * Handle the User "updated" event.
     * Update user's level_id based on reward_points when points change.
     */
    public function updated(User $user): void
    {
        // Check if reward_points was changed
        if ($user->wasChanged('reward_points')) {
            $this->updateUserLevel($user);
        }

        // -----------------------------
        // FOLLOWER / FOLLOWING QUEST CHECK
        // -----------------------------
        $followersChanged  = $user->wasChanged('followers_count');
        $followingChanged  = $user->wasChanged('following_count');

        if (!$followersChanged && !$followingChanged) {
            return; // nothing to do
        }

        Log::info("Checking follow-based quests for user {$user->id}", [
            'followers_changed' => $followersChanged,
            'following_changed' => $followingChanged,
        ]);

        try {
            // Run ONLY what changed
            if ($followersChanged) {
                $this->questService->checkFollowersQuest($user);
            }

            if ($followingChanged) {
                $this->questService->checkFollowingQuest($user);
            }
        } catch (\Throwable $e) {
            Log::error("Follow quest check failed for user {$user->id}: " . $e->getMessage());
        }
    }

    /**
     * Update user's level based on reward_points.
     */
    private function updateUserLevel(User $user): void
    {
        $rewardPoints = $user->reward_points ?? 0;

        // Find the level where reward_points falls within the range
        $level = Level::where('from_points', '<=', $rewardPoints)
            ->where('to_points', '>=', $rewardPoints)
            ->first();

        if ($level) {
            // Get the current level_id (original value if updating, current if creating)
            $currentLevelId = $user->getOriginal('level_id') ?? $user->level_id;

            // Only update if level_id is different to avoid unnecessary updates
            if ($currentLevelId !== $level->id) {
                // Use updateQuietly to prevent triggering the observer again
                $user->updateQuietly(['level_id' => $level->id]);

                DB::table('user_level_histories')->insertOrIgnore([
                    'id'          => (string) \Illuminate\Support\Str::uuid(),
                    'user_id'     => $user->id,
                    'level_id'    => $level->id,
                    'achieved_at' => now(),
                ]);

                Log::info('User level updated', [
                    'user_id' => $user->id,
                    'reward_points' => $rewardPoints,
                    'old_level_id' => $currentLevelId,
                    'new_level_id' => $level->id,
                ]);
            }
        } else {
            // No level found for this point range - log warning
            Log::warning('No level found for reward points', [
                'user_id' => $user->id,
                'reward_points' => $rewardPoints,
            ]);
        }
    }
}
