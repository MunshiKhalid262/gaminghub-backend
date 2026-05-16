<?php

namespace App\Services\Twitch;

use Illuminate\Support\Facades\Http;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Log;
use App\Events\StreamStartedEvent;
use App\Events\StreamStoppedEvent;
use App\Events\NotifyStreamStarted;
use App\Helpers\FrontendRedirectResolver;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use App\Models\Stream;

class TwitchService
{
    protected $clientId;
    protected $clientSecret;
    protected $baseUrl = "https://api.twitch.tv/helix";

    public function __construct()
    {
        $this->clientId = config('services.twitch.client_id');
        $this->clientSecret = config('services.twitch.client_secret');
    }

    /**
     * 🔹 Fetch streams for multiple Twitch user IDs
     */
    public function getLiveStreams(array $providerIds)
    {
        if (empty($providerIds)) {
            return [];
        }

        $url = $this->baseUrl . "/streams?" . http_build_query([
            'user_id' => $providerIds
        ], '', '&', PHP_QUERY_RFC3986);

        $token = $this->getValidAppAccessToken();

        $response = Http::withHeaders([
            'Authorization' => "Bearer $token",
            'Client-Id' => $this->clientId,
        ])->get($url);

        if ($response->failed()) {
            return [];
        }

        return $response->json('data') ?? [];
    }

    /**
     * 🔹 Fetch stream info for a single Twitch user
     */
    public function getUserStream(string $providerId)
    {
        $streams = $this->getLiveStreams([$providerId]);
        return $streams[0] ?? null;
    }

    /**
     * 🔹 Request an APP token using client credentials
     */
    public function generateAppAccessToken()
    {
        $response = Http::asForm()->post("https://id.twitch.tv/oauth2/token", [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'client_credentials',
        ]);

        if ($response->failed()) {
            return null;
        }

        $data = $response->json();

        // Cache token for later use (1 hr expiry)
        cache()->put('twitch_app_token', $data['access_token'], now()->addSeconds($data['expires_in']));

        return $data['access_token'];
    }

    /**
     * 🔹 Get a cached token or generate new if expired
     */
    private function getValidAppAccessToken()
    {
        return cache()->remember('twitch_app_token', 3600, function () {
            return $this->generateAppAccessToken();
        });
    }

    /**
     * 🔹 Subscribe to stream.online & stream.offline for a Twitch user
     */
    public function subscribeToStreamEvents(string $providerId): bool
    {
        $online = $this->createSubscription('stream.online', $providerId);
        $offline = $this->createSubscription('stream.offline', $providerId);

        return $online && $offline;
    }

    /**
     * 🔹 Generic method to subscribe to a Twitch EventSub topic
     */
    private function createSubscription(string $eventType, string $providerId): bool
    {
        $callbackUrl = route('twitch.webhook.callback', [
            'event' => $eventType,
        ]);

        $token = $this->getValidAppAccessToken();

        $response = Http::withHeaders([
            'Client-ID' => $this->clientId,
            'Authorization' => "Bearer {$token}",
            'Content-Type' => 'application/json',
        ])->post("{$this->baseUrl}/eventsub/subscriptions", [
            'type' => $eventType,
            'version' => '1',
            'condition' => [
                'broadcaster_user_id' => $providerId,
            ],
            'transport' => [
                'method' => 'webhook',
                'callback' => $callbackUrl,
                'secret' => config('services.twitch.webhook_secret'),
            ],
        ]);

        if ($response->failed()) {
            Log::error("EventSub {$eventType} Subscription Failed", [
                'extra' => [
                    'providerId' => $providerId,
                    'body' => $response->json(),
                ]
            ]);
            return false;
        }

        Log::info("Subscribed to Twitch {$eventType} for provider_id={$providerId}");
        return true;
    }

    public function handleEvent($request, string $eventType, array $data)
    {
        $frontend = FrontendRedirectResolver::resolve($request);
        Log::info("Handling Twitch Event: {$eventType} for broadcaster_user_id={$data['broadcaster_user_id']}");
        Log::info("Resolved frontend URL: {$frontend}");
        $domain = parse_url($frontend, PHP_URL_HOST);
        $twitchUserId = $data['broadcaster_user_id'] ?? null;

        if (!$twitchUserId) {
            Log::warning("⚠ Missing broadcaster_user_id");
            return false;
        }

        $account = SocialAccount::where('provider', 'twitch')
            ->where('provider_id', $twitchUserId)
            ->first();

        if (!$account) {
            Log::warning("⚠ Unknown Twitch account: {$twitchUserId}");
            return false;
        }

        $user = $account->user;

        if ($eventType === 'stream.online') {
            $user->update([
                'twitch_is_live' => true,
                'twitch_stream_id' => $data['id'] ?? null,
            ]);

            Stream::updateOrCreate(
                ['session_id' => $data['id']],
                [
                    'provider_id'   => $account->provider_id,
                    'user_id'       => $user->id,
                    'username'      => $account->username,
                    'title'          => $data['title'] ?? '',
                    'game_name'      => $data['game_name'] ?? '',
                    'viewer_count'   => $data['viewer_count'] ?? 0,
                    'thumbnail_url' => isset($data['thumbnail_url'])
                        ? str_replace('{width}x{height}', '480x270', $data['thumbnail_url'])
                        : null,
                    'embed_url'     => "https://player.twitch.tv/?channel={$account->username}&parent={$domain}",
                    'stream_page_url' => "https://twitch.tv/{$account->username}",
                    'started_at'    => now(),
                    'ended_at'      => null,
                ]
            );

            event(new StreamStartedEvent([
                'user_id' => $user->id,
                'username' => $account->username,
                'stream' => $data
            ]));
        }

        if ($eventType === 'stream.offline') {
            $user->update([
                'twitch_is_live' => false,
                'twitch_stream_id' => null,
            ]);

            Stream::where('user_id', $user->id)
                ->update([
                    'ended_at' => now(),
                ]);

            event(new StreamStoppedEvent([
                'user_id' => $user->id,
                'username' => $account->username,
            ]));
        }

        return true;
    }
}
