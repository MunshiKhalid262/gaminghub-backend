<?php

namespace App\Services\Quest\Contracts;

interface QuestVerifierInterface
{
    public function verify($user, $quest, $config): bool;

    public function getErrorMessageKey(): string;
}
