<?php

namespace App\Services\Quest\Verifiers\Creator;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CreatorFollowersVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        $required = $config['min_followers'] ?? 0;

        return $user->followers()->count() >= $required;
    }

    public function getErrorMessageKey(): string
    {
        return 'insufficient_followers';
    }
}
