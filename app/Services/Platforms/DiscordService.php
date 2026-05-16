<?php

namespace App\Services\Platforms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DiscordService implements BasePlatformService
{
    public function verifyAction(string $actionType, array $config, string $userId, string $accessToken): bool
    {
        switch ($actionType) {
            case 'link_account':
                return true;

            case 'join_server':
            case 'subscribe_channel':
                return $this->verifyServerJoin($config['url'] ?? null, $userId, $accessToken);

            default:
                Log::warning("DiscordService: Unsupported action type '{$actionType}'");
                return false;
        }
    }

    protected function verifyServerJoin(?string $inviteUrl, string $userId, string $token): bool
    {
        if (!$inviteUrl)
            return false;

        // Extract invite code from URL (e.g. https://discord.gg/abc123)
        $inviteCode = basename(parse_url($inviteUrl, PHP_URL_PATH));

        // Retrieve user’s guilds
        $guildsResponse = Http::withToken($token)->get('https://discord.com/api/users/@me/guilds');
        if (!$guildsResponse->ok())
            return false;

        // You might map guilds to server codes if you store them in quests
        $guilds = collect($guildsResponse->json() ?? []);
        return $guilds->contains(fn($g) => str_contains(strtolower($inviteUrl), strtolower($g['id'] ?? '')));
    }
}
