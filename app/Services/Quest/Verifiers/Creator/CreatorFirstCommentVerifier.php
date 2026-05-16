<?php

namespace App\Services\Quest\Verifiers\Creator;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CreatorFirstCommentVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->comments()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_comments_found';
    }
}
