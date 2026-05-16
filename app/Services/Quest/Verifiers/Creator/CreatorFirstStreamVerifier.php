<?php

namespace App\Services\Quest\Verifiers\Creator;

use App\Services\Quest\Contracts\QuestVerifierInterface;

class CreatorFirstStreamVerifier implements QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool
    {
        return $user->streams()->exists();
    }

    public function getErrorMessageKey(): string
    {
        return 'no_streams_found';
    }
}
