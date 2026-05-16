<?php

namespace App\Services\Quest\Verifiers\Creator;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CreatorFirstPostVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->posts()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_posts_found';
    }
}
