<?php

namespace App\Services\Quest\Verifiers\Podcast;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class PodcastFirstPostVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->podcasts()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_posts_found';
    }
}
