<?php

namespace App\Services\Quest\Verifiers\Creator;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CreatorFollowingVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        $required = $config['min_following'] ?? 0;

        return $user->following()->count() >= $required;
    }

    public function getErrorMessageKey(): string
    {
        return 'insufficient_following';
    }
}
