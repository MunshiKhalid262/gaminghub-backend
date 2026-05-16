<?php

namespace App\Services\Platforms;

interface BasePlatformService
{
    /**
     * Verify user’s action for a given quest type.
     */
    public function verifyAction(string $actionType, array $config, string $userId, string $accessToken): bool;
}
