<?php

namespace App\Services\Platforms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TwitterService implements BasePlatformService
{
    public function verifyAction(string $actionType, array $config, string $userId, string $accessToken): bool
    {
        switch ($actionType) {
            case 'link_account':
                return true;

            case 'follow_account':
                return $this->verifyFollow($config['url'] ?? null, $userId, $accessToken);

            case 'like_post':
                return $this->verifyLike($config['url'] ?? null, $userId, $accessToken);

            default:
                Log::warning("TwitterService: Unsupported action type '{$actionType}'");
                return false;
        }
    }

    protected function verifyFollow(?string $targetUrl, string $userId, string $token): bool
    {
        if (!$targetUrl)
            return false;

        // Extract username from URL like https://twitter.com/xyz
        $username = basename(parse_url($targetUrl, PHP_URL_PATH));

        // 1️⃣ Get target user ID
        $targetResponse = Http::withToken($token)->get("https://api.twitter.com/2/users/by/username/{$username}");
        if (!$targetResponse->ok())
            return false;

        $targetId = $targetResponse->json('data.id');

        // 2️⃣ Check if following
        $followResponse = Http::withToken($token)->get("https://api.twitter.com/2/users/{$userId}/following");
        if (!$followResponse->ok())
            return false;

        $follows = collect($followResponse->json('data') ?? []);
        return $follows->contains(fn($f) => $f['id'] === $targetId);
    }

    protected function verifyLike(?string $postUrl, string $userId, string $token): bool
    {
        if (!$postUrl)
            return false;

        // Extract tweet ID from URL (e.g. https://twitter.com/user/status/12345)
        preg_match('/status\/(\d+)/', $postUrl, $matches);
        $tweetId = $matches[1] ?? null;

        if (!$tweetId)
            return false;

        // Check liked tweets
        $likesResponse = Http::withToken($token)->get("https://api.twitter.com/2/users/{$userId}/liked_tweets");
        if (!$likesResponse->ok())
            return false;

        $liked = collect($likesResponse->json('data') ?? []);
        return $liked->contains(fn($t) => $t['id'] === $tweetId);
    }
}
