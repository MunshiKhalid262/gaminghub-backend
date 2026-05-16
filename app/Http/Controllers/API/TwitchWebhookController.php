<?php

namespace App\Http\Controllers\API;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use App\Models\SocialAccount;
use App\Events\StreamStartedEvent;
use App\Events\StreamStoppedEvent;
use Illuminate\Support\Facades\Http;
use App\Services\Twitch\TwitchService;
use App\Services\TranslationService;

class TwitchWebhookController extends Controller
{
    protected TwitchService $twitch;
    protected TranslationService $translationService;

    public function __construct(TwitchService $twitch, TranslationService $translationService)
    {
        $this->twitch = $twitch;
        $this->translationService = $translationService;
    }
    public function handle(Request $request, string $event)
    {
        try {
            Log::info("🔔 Twitch webhook received: {$event}", [
                'extra' => [
                    'headers' => $request->headers->all(),
                    'body' => $request->getContent(),
                ]
            ]);

            // Handle EventSub verification challenge
            if ($request->has('challenge')) {
                Log::info("🔐 Responding to Twitch EventSub verification challenge");
                return response($request->input('challenge'), 200)
                    ->header('Content-Type', 'text/plain');
            }

            // Validate security signature
            if (!$this->verifySignature($request)) {
                Log::warning("❌ Twitch webhook signature validation failed!");
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_signature', 'messages'), 403);
            }

            return $this->twitch->handleEvent($request, $event, $request->input('event', []));
        } catch (\Throwable $e) {
            Log::error("🚨 Twitch webhook error: {$e->getMessage()}", [
                'extra' => [
                    'trace' => $e->getTraceAsString(),
                    'body' => $request->getContent(),
                ]
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('webhook_error', 'messages'), 500);
        }
    }

    /**
     * 🛡️ Verify Twitch signature using webhook secret
     */
    private function verifySignature(Request $request): bool
    {
        $secret = config('services.twitch.webhook_secret');

        $messageID = $request->header('Twitch-Eventsub-Message-Id');
        $timestamp = $request->header('Twitch-Eventsub-Message-Timestamp');
        $messageBody = $request->getContent();

        $computedSignature = "sha256=" . hash_hmac(
            'sha256',
            $messageID . $timestamp . $messageBody,
            $secret
        );

        $incomingSignature = $request->header('Twitch-Eventsub-Message-Signature');

        return hash_equals($computedSignature, $incomingSignature);
    }

    public function list()
    {
        $clientId = config('services.twitch.client_id');
        $secret = config('services.twitch.client_secret');

        // Get App Access Token
        $tokenResponse = Http::asForm()->post('https://id.twitch.tv/oauth2/token', [
            'client_id' => $clientId,
            'client_secret' => $secret,
            'grant_type' => 'client_credentials',
        ]);

        if ($tokenResponse->failed()) {
            return response()->json([
                'error' => 'Unable to fetch access token',
                'details' => $tokenResponse->json()
            ], 400);
        }

        $accessToken = $tokenResponse->json()['access_token'];

        // Fetch all EventSub subscriptions
        $response = Http::withHeaders([
            'Client-ID' => $clientId,
            'Authorization' => 'Bearer ' . $accessToken,
        ])->get('https://api.twitch.tv/helix/eventsub/subscriptions');

        if ($response->failed()) {
            return response()->json([
                'error' => 'Failed to fetch Twitch subscriptions',
                'details' => $response->json()
            ], 400);
        }

        return response()->json([
            'success' => true,
            'total' => $response->json()['total'] ?? 0,
            'subscriptions' => $response->json()['data'] ?? [],
        ], 200);
    }
}
