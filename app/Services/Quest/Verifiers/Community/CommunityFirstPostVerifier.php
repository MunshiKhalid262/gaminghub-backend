<?php

namespace App\Services\Quest\Verifiers\Community;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CommunityFirstPostVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->forumTopics()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_posts_found';
    }
}
