<?php

namespace App\Services\Platforms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TwitchService implements BasePlatformService
{
    public function verifyAction(string $actionType, array $config, string $userId, string $accessToken): bool
    {
        try {
            switch ($actionType) {
                case 'link_account':
                    return true;

                case 'follow_channel':
                    return $this->verifyFollowChannel($config['url'] ?? null, $userId, $accessToken);

                default:
                    Log::warning("TwitchService: Unsupported action type '{$actionType}'");
                    return false;
            }
        } catch (\Throwable $e) {
            Log::error("TwitchService::verifyAction error", [
                'actionType' => $actionType,
                'message' => $e->getMessage(),
            ]);
            return false;
        }
    }

    protected function verifyFollowChannel(?string $channelUrl, string $userId, string $token): bool
    {
        if (!$channelUrl) {
            Log::warning("TwitchService: Missing channel URL");
            return false;
        }

        // Extract channel name from URL (e.g., https://www.twitch.tv/CHANNEL_NAME)
        $channelName = basename(parse_url($channelUrl, PHP_URL_PATH));

        // 1️⃣ Get broadcaster ID
        $userResponse = Http::withHeaders([
            'Authorization' => "Bearer {$token}",
            'Client-Id' => config('services.twitch.client_id'),
        ])->get("https://api.twitch.tv/helix/users", [
                    'login' => $channelName,
                ]);

        if (!$userResponse->ok() || empty($userResponse->json('data')[0]['id'])) {
            Log::error("TwitchService: Failed to fetch broadcaster ID", ['channel' => $channelName]);
            return false;
        }

        $broadcasterId = $userResponse->json('data')[0]['id'];

        // 2️⃣ Verify if the user follows that broadcaster
        $followResponse = Http::withHeaders([
            'Authorization' => "Bearer {$token}",
            'Client-Id' => config('services.twitch.client_id'),
        ])->get("https://api.twitch.tv/helix/users/follows", [
                    'from_id' => $userId,
                    'to_id' => $broadcasterId,
                ]);

        if (!$followResponse->ok()) {
            Log::error("TwitchService: Failed to check follow status", ['response' => $followResponse->json()]);
            return false;
        }

        return $followResponse->json('total', 0) > 0;
    }
}
