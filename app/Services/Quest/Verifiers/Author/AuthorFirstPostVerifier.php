<?php

namespace App\Services\Quest\Verifiers\Author;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class AuthorFirstPostVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->articles()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_posts_found';
    }
}
