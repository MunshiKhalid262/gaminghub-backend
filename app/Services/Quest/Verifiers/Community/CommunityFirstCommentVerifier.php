<?php

namespace App\Services\Quest\Verifiers\Community;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CommunityFirstCommentVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->forumComments()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_comments_found';
    }
}
