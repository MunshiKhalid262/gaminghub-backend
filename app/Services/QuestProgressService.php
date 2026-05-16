<?php

namespace App\Services;

use App\Models\Quest;
use App\Models\QuestCompletion;
use Carbon\Carbon;

class QuestProgressService
{
    public function calculate($user, Quest $quest)
    {
        $config = $quest->config ?? [];
        $type = $config['type'] ?? null;

        return match ($type) {

            'login_streak'      => $this->loginStreakProgress($user, $quest),
            'followers_count'   => $this->followersProgress($user, $quest),
            'following_count'   => $this->followingProgress($user, $quest),

            default => null
        };
    }

    /*
    |--------------------------------------------------------------------------
    | LOGIN STREAK
    |--------------------------------------------------------------------------
    */
    private function loginStreakProgress($user, $quest)
    {
        if (!$quest->streak_enabled) {
            return null;
        }

        $attemptCompleted = 0;

        if ($user && !$user->is_guest) {

            $lastBonusClaim = QuestCompletion::where('quest_id', $quest->id)
                ->where('user_id', $user->id)
                ->where('is_bonus_claim', true)
                ->latest('claimed_at')
                ->first();

            $attemptCompleted = QuestCompletion::where('quest_id', $quest->id)
                ->where('user_id', $user->id)
                ->where('is_bonus_claim', false)
                ->when($lastBonusClaim, fn($q) => $q->where('claimed_at', '>', $lastBonusClaim->claimed_at))
                ->count();

            if ($lastBonusClaim && Carbon::parse($lastBonusClaim->claimed_at)->isToday()) {
                $attemptCompleted = 0;
            }
        }

        $attemptNeeded = $quest->required_days ?? 7;

        return [
            'attempt_needed' => (int) $attemptNeeded,
            'attempt_completed' => (int) $attemptCompleted,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | FOLLOWERS COUNT
    |--------------------------------------------------------------------------
    */
    private function followersProgress($user, $quest)
    {
        $required = $quest->config['min_followers'] ?? 0;
        $actual = 0;

        if ($user && !$user->is_guest) {
            $actual = $user->followers_count ?? 0;
        }

        return [
            'attempt_needed' => (int) $required,
            'attempt_completed' => (int) $actual,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | FOLLOWING COUNT
    |--------------------------------------------------------------------------
    */
    private function followingProgress($user, $quest)
    {
        $required = $quest->config['min_following'] ?? 0;
        $actual = 0;
        if ($user && !$user->is_guest) {
            $actual = $user->following()->count();
        }

        return [
            'attempt_needed' => (int) $required,
            'attempt_completed' => (int) $actual,
        ];
    }
}
