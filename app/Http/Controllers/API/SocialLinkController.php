<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\{User, Quest, QuestCompletion, RewardPointsHistory};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{App, Log, Crypt, DB, Http};
use Laravel\Socialite\Facades\Socialite;
use Throwable;
use App\Helpers\ApiResponse;
use App\Services\QuestVerificationService;
use App\Models\SocialAccount;
use App\Services\Twitch\TwitchService;
use App\Services\TranslationService;
use App\Helpers\FrontendRedirectResolver;
use App\Services\Telegram\TelegramBotResolver;

class SocialLinkController extends Controller
{
    protected $twitch;
    protected TranslationService $translationService;

    public function __construct(TwitchService $twitch, TranslationService $translationService)
    {
        $this->twitch = $twitch;
        $this->translationService = $translationService;
    }
    /**
     * Redirect user to provider's authorization page.
     */
    public function connect(Request $request, string $provider)
    {
        // innitial values for catch block
        $frontendOverride = null;
        $platform = null;
        $frontendOverride = $request->input('redirect_uri');
        $platform = $request->input('platform');
        $allowed = config('frontend.whitelist_domains', []);
        $locale = App::getLocale();
        if ($platform === 'rov_web' && $frontendOverride) {
            if (!in_array(parse_url($frontendOverride, PHP_URL_HOST), $allowed)) {
                $frontendOverride = null;
            }
        } elseif ($platform !== 'mobile') {
            $frontendOverride = null;
        }
        try {
            $user = $request->user('sanctum');
            $questId = $request->input('quest_id');

            if (!$questId) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('missing_quest_id', 'messages'), 400);
            }

            if ($provider === 'telegram') {
                $state = $this->generateEncryptedState($user->id, $questId, $request, false, $frontendOverride, $platform);
                $locale = App::getLocale();
                $bot = TelegramBotResolver::resolve($locale);
                return ApiResponse::success([
                    'provider' => 'telegram',
                    'bot_username' => $bot['username'],
                    'callback_url' => config('app.url') . "/api/v1/app/social/callback/telegram",
                    'state' => $state,
                ], $this->translationService->getTranslationForApiResponse('telegram_widget_generated', 'messages'));
            }

            Log::info("User #{$user->id} initiating link with {$provider} for quest #{$questId}");

            $redirectUrl = match ($provider) {
                'discord' => $this->getDiscordRedirectUrl($user, $questId, $request, $frontendOverride, $platform),
                'twitter' => $this->getTwitterRedirectUrl($user, $questId, $request, $frontendOverride, $platform),
                'twitch' => $this->getTwitchRedirectUrl($user, $questId, $request, false, $frontendOverride, $platform),
                default => throw new \Exception("Unsupported provider: {$provider}")
            };

            return ApiResponse::success(['redirect_url' => $redirectUrl], $this->translationService->getTranslationForApiResponse('redirect_url_generated', 'messages', ['provider' => $provider]));
        } catch (Throwable $e) {
            Log::error("Social connect error for {$provider}: {$e->getMessage()}");
            $frontend = $frontendOverride
                ? ($platform === 'mobile'
                    ? $frontendOverride
                    : rtrim($frontendOverride, '/'))
                : FrontendRedirectResolver::resolveByLocale($locale);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Redirecting to frontend URL: " . $frontend . "/missions");
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('failed_to_generate_redirect_url', 'messages', ['provider' => $provider]) ?? 'Failed to generate redirect URL',
                400,
                ['redirect_url' => $frontend . "/missions"]
            );
        }
    }

    public function linkTwitch(Request $request)
    {
        try {
            $user = $request->user('sanctum');

            // 1. Fetch Twitch link quest dynamically
            $quest = Quest::where('is_active', true)
                ->where('config->type', 'link_account')  // must be link type
                ->where('platform', 'twitch')            // must be Twitch
                ->first();

            if (!$quest) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse(
                        'twitch_link_quest_not_found',
                        'messages'
                    ),
                    404
                );
            }

            Log::info("User #{$user->id} linking twitch account for quest #{$quest->id}");

            // 2. Generate Twitch redirect URL
            $redirectUrl = $this->getTwitchRedirectUrl($user, $quest->id, $request, true, '', 'questhub-web');

            // 3. Return cleaned & consistent response
            return ApiResponse::success([
                'provider' => 'twitch',
                'quest_id' => $quest->id,
                'redirect_url' => $redirectUrl,
            ], $this->translationService->getTranslationForApiResponse(
                'redirect_url_generated',
                'messages',
                ['provider' => 'twitch']
            ));
        } catch (Throwable $e) {
            Log::error("Twitch connect error: " . $e->getMessage());
            $frontend = FrontendRedirectResolver::resolve($request);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Redirecting to frontend URL: " . $frontend . "/social");

            return ApiResponse::error(
                [
                    'redirect_url' => $frontend . "/social",
                    'provider' => 'twitch'
                ],
                $this->translationService->getTranslationForApiResponse(
                    'failed_to_generate_redirect_url',
                    'messages',
                    ['provider' => 'twitch']
                )
            );
        }
    }


    /**
     * Handle callback after user authorizes the app.
     */
    public function handleCallback(Request $request, string $provider)
    {
        /**
         * Variables that must survive try/catch
         */
        $locale = null;
        $isSocial = false;
        $frontendOverride = null;
        $platform = 'desktop';

        try {

            Log::debug("[handleCallback] request():", [
                "extra" => [
                    'id' => $request->input('id'),
                    'username' => $request->input('username'),
                    'first_name' => $request->input('first_name'),
                    'last_name' => $request->input('last_name'),
                    'photo_url' => $request->input('photo_url'),
                    'token' => null,
                    'refreshToken' => null,
                ]
            ]);

            /**
             * ------------------------------------------------------------------
             * Early state parsing
             * ------------------------------------------------------------------
             * Needed so catch block can still resolve correct frontend/platform
             */
            $statePayload = $request->input('state') ?? $request->query('state');

            if ($statePayload) {
                try {
                    $earlyState = $this->parseStatePayload($provider, $statePayload);

                    $locale = $earlyState['locale'] ?? null;
                    $isSocial = $earlyState['is_social'] ?? false;
                    $frontendOverride = $earlyState['frontend_override'] ?? null;
                    $platform = $earlyState['platform'] ?? 'desktop';
                } catch (Throwable $e) {

                    Log::warning('[handleCallback] Early state parse failed', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return DB::transaction(function () use (
                $request,
                $provider,
                &$locale,
                &$isSocial,
                &$frontendOverride,
                &$platform
            ) {

                /**
                 * ------------------------------------------------------------------
                 * Validate state payload
                 * ------------------------------------------------------------------
                 */
                $statePayload = $request->input('state') ?? $request->query('state');

                if (!$statePayload) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse(
                            'missing_state_parameter',
                            'messages'
                        ),
                        400
                    );
                }

                /**
                 * ------------------------------------------------------------------
                 * Parse state
                 * ------------------------------------------------------------------
                 */
                $stateData = $this->parseStatePayload($provider, $statePayload);

                /**
                 * ------------------------------------------------------------------
                 * Load state values
                 * ------------------------------------------------------------------
                 */
                $locale = $stateData['locale'] ?? null;
                $isSocial = $stateData['is_social'] ?? false;
                $frontendOverride = $stateData['frontend_override'] ?? null;
                $platform = $stateData['platform'] ?? 'desktop';

                /**
                 * ------------------------------------------------------------------
                 * Load user and quest
                 * ------------------------------------------------------------------
                 */
                $user = User::findOrFail($stateData['user_id']);
                $quest = Quest::findOrFail($stateData['quest_id']);

                Log::info(
                    "Handling {$provider} callback for user #{$user->id}, quest #{$quest->id}, platform: {$platform}"
                );

                /**
                 * ------------------------------------------------------------------
                 * Fetch social user
                 * ------------------------------------------------------------------
                 */
                if ($provider === 'telegram') {

                    $socialUser = (object) [
                        'id' => $request->input('id'),
                        'username' => $request->input('username'),
                        'first_name' => $request->input('first_name'),
                        'last_name' => $request->input('last_name'),
                        'photo_url' => $request->input('photo_url'),
                        'token' => null,
                        'refreshToken' => null,
                    ];
                } else {

                    $socialUser = $this->fetchSocialUser(
                        $provider,
                        $request,
                        $stateData
                    );
                }

                Log::debug("Fetched social user data", [
                    'data' => $socialUser
                ]);

                /**
                 * ------------------------------------------------------------------
                 * Prevent duplicate social links
                 * ------------------------------------------------------------------
                 */
                $existing = SocialAccount::query()
                    ->where('provider', $provider)
                    ->where('provider_id', $socialUser->id)
                    ->where('user_id', '!=', $user->id)
                    ->first();

                if ($existing) {

                    Log::warning(
                        "Duplicate social link attempt: {$provider} {$socialUser->id} already linked to user {$existing->user_id}"
                    );

                    $frontend = $this->resolveFrontend(
                        $frontendOverride,
                        $platform,
                        $locale
                    );

                    $path = $this->resolveFrontendPath(
                        $platform,
                        $isSocial
                    );

                    return redirect()->to(
                        $frontend . $path . "?error={$provider}_account_in_use"
                    );
                }

                /**
                 * ------------------------------------------------------------------
                 * Link social account
                 * ------------------------------------------------------------------
                 */
                $user->socialAccounts()->updateOrCreate(
                    [
                        'provider' => $provider,
                    ],
                    [
                        'provider_id' => $socialUser->id,
                        'token' => $socialUser->token,
                        'username' => $socialUser->username ?? null,
                        'refresh_token' => $socialUser->refreshToken ?? null,
                        'expires_at' => isset($socialUser->expiresIn)
                            ? now()->addSeconds($socialUser->expiresIn)
                            : null,
                    ]
                );

                /**
                 * ------------------------------------------------------------------
                 * Twitch EventSub
                 * ------------------------------------------------------------------
                 */
                if ($provider === 'twitch') {

                    try {

                        $this->twitch->subscribeToStreamEvents(
                            $socialUser->id
                        );
                    } catch (\Exception $e) {

                        Log::error(
                            "Failed EventSub subscription: " . $e->getMessage()
                        );
                    }
                }

                /**
                 * ------------------------------------------------------------------
                 * Quest verification
                 * ------------------------------------------------------------------
                 */
                $isVerified = true;

                QuestCompletion::create([
                    'user_id' => $user->id,
                    'quest_id' => $quest->id,
                    'status' => $isVerified ? 'approved' : 'rejected',
                    'approved_at' => $isVerified ? now() : null,
                    'approved_by' => $isVerified ? $user->id : null,
                ]);

                /**
                 * ------------------------------------------------------------------
                 * Reward points
                 * ------------------------------------------------------------------
                 */
                if ($isVerified) {

                    RewardPointsHistory::create([
                        'user_id' => $user->id,
                        'quest_id' => $quest->id,
                        'points' => $quest->points,
                        'points_left' => $quest->points,
                        'type' => 'earn',
                        'status' => 'inactive',
                    ]);
                }

                /**
                 * ------------------------------------------------------------------
                 * Redirect success
                 * ------------------------------------------------------------------
                 */
                $frontend = $this->resolveFrontend(
                    $frontendOverride,
                    $platform,
                    $locale
                );

                $path = $this->resolveFrontendPath(
                    $platform,
                    $isSocial
                );

                return redirect()->to($frontend . $path);
            });
        } catch (Throwable $e) {

            Log::error(
                "Failed to handle {$provider} callback: {$e->getMessage()}",
                [
                    'trace' => $e->getTraceAsString(),
                    'locale' => $locale,
                    'is_social' => $isSocial,
                    'platform' => $platform,
                ]
            );

            /**
             * ------------------------------------------------------------------
             * Resolve frontend even during failure
             * ------------------------------------------------------------------
             */
            $frontend = $this->resolveFrontend(
                $frontendOverride,
                $platform,
                $locale ?? config('frontend.default')
            );

            $path = $this->resolveFrontendPath(
                $platform,
                $isSocial
            );

            return redirect()->to(
                $frontend . $path . '?error=callback_failed'
            );
        }
    }

    /**
     * --------------------------------------------------------------------------
     * Resolve frontend path
     * --------------------------------------------------------------------------
     */
    private function resolveFrontendPath(
        ?string $platform,
        bool $isSocial
    ): string {

        if (in_array($platform, ['mobile', 'rov_web'], true)) {
            return '';
        }

        return $isSocial
            ? '/social'
            : '/missions';
    }

    protected function resolveFrontend(?string $override, ?string $platform, ?string $locale): string
    {
        if ($override) {
            return $platform === 'mobile'
                ? $override
                : rtrim($override, '/');
        }

        return FrontendRedirectResolver::resolveByLocale($locale);
    }



    /* --------------------------------------------------------------------
     * PLATFORM SPECIFIC HANDLERS
     * ------------------------------------------------------------------*/

    protected function getDiscordRedirectUrl(
        User $user,
        string $questId,
        Request $request,
        ?string $frontendOverride = null,
        ?string $platform = null
    ): string {
        $state = $this->generateEncryptedState($user->id, $questId, $request, false, $frontendOverride, $platform);

        return Socialite::driver('discord')
            ->stateless()
            ->with(['state' => $state])
            ->redirect()
            ->getTargetUrl();
    }

    protected function getTwitterRedirectUrl(
        User $user,
        string $questId,
        Request $request,
        ?string $frontendOverride = null,
        ?string $platform = null
    ): string {
        $clientId = config('services.twitter.client_id');
        $redirectUri = config('services.twitter.redirect');
        $scope = 'tweet.read users.read offline.access';

        $codeVerifier = bin2hex(random_bytes(64));
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $state = base64_encode(json_encode([
            'user_id' => $user->id,
            'quest_id' => $questId,
            'code_verifier' => $codeVerifier,
            'locale' => $this->isLocalhostOrigin($request) ? 'local' : App::getLocale(),
            'is_social' => false,
            'frontend_override' => $frontendOverride,
            'platform' => $platform,
        ]));

        return 'https://x.com/i/oauth2/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => urlencode($state),
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    protected function getTwitchRedirectUrl(
        User $user,
        string $questId,
        Request $request,
        bool $isSocial = false,
        ?string $frontendOverride = null,
        ?string $platform = null
    ): string {
        $clientId = config('services.twitch.client_id');
        $redirectUri = config('services.twitch.redirect');
        $scope = 'user:read:email';

        $state = $this->generateEncryptedState($user->id, $questId, $request, $isSocial, $frontendOverride, $platform);

        return 'https://id.twitch.tv/oauth2/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
        ]);
    }

    protected function getTelegramRedirectUrl(User $user, string $questId, Request $request): string
    {
        $botUsername = config('services.telegram.bot_username');
        $callbackUrl = config('app.url') . "/api/v1/app/social/callback/telegram";
        $widgetUrl = "https://telegram.org/js/telegram-widget.js?22"
            . "&data-telegram-login=" . $botUsername
            . "&data-size=large"
            . "&data-userpic=false"
            . "&data-request-access=write"
            . "&data-auth-url={$callbackUrl}";
        $state = $this->generateEncryptedState($user->id, $questId, $request);
        return $widgetUrl . "&data-state=" . urlencode($state);
    }

    /* --------------------------------------------------------------------
     * CALLBACK HELPERS
     * ------------------------------------------------------------------*/

    protected function parseStatePayload(string $provider, string $payload): array
    {
        if (in_array($provider, ['discord', 'twitch', 'telegram'])) {
            return json_decode(Crypt::decrypt($payload), true);
        }

        if ($provider === 'twitter') {
            $decoded = json_decode(base64_decode(urldecode($payload)), true);
            if (!$decoded || !isset($decoded['user_id'], $decoded['quest_id'], $decoded['code_verifier'])) {
                throw new \Exception("Invalid or missing Twitter state");
            }
            return $decoded;
        }

        throw new \Exception("Unsupported provider: {$provider}");
    }

    protected function fetchSocialUser(string $provider, Request $request, array $stateData)
    {
        return match ($provider) {
            'discord' => Socialite::driver('discord')->stateless()->user(),
            'twitter' => $this->getTwitterAccessToken($request->input('code'), $stateData['code_verifier']),
            'twitch' => $this->getTwitchAccessToken($request->input('code')),
            'telegram' => (object) [
                'id' => $request->input('id'),
                'username' => $request->input('username'),
                'first_name' => $request->input('first_name'),
                'last_name' => $request->input('last_name'),
                'photo_url' => $request->input('photo_url'),
                'token' => null,
                'refreshToken' => null,
            ],
            default => throw new \Exception("Unsupported provider: {$provider}")
        };
    }


    /* --------------------------------------------------------------------
     * TOKEN FETCHING / USER HELPERS
     * ------------------------------------------------------------------*/

    protected function getTwitterAccessToken(string $code, string $codeVerifier)
    {
        $clientId = config('services.twitter.client_id');
        $clientSecret = config('services.twitter.client_secret');
        $redirectUri = config('services.twitter.redirect');

        $response = Http::asForm()->withHeaders([
            'Authorization' => 'Basic ' . base64_encode("{$clientId}:{$clientSecret}"),
        ])->post('https://api.twitter.com/2/oauth2/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
            'client_id' => $clientId,
        ]);

        if ($response->failed()) {
            throw new \Exception('Twitter OAuth2 token request failed: ' . $response->body());
        }

        $tokenData = $response->json();

        Log::debug("Twitter token response", ['data' => $tokenData]);

        // Fetch actual Twitter user profile using the access token
        $userResponse = Http::withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
        ])->get('https://api.twitter.com/2/users/me', [
            'user.fields' => 'id,username,name',
        ]);

        if ($userResponse->failed()) {
            throw new \Exception('Twitter user fetch failed: ' . $userResponse->body());
        }

        Log::debug("Twitter user response", ['data' => $userResponse->json()]);
        $userData = $userResponse->json()['data'];
        Log::debug("Twitter user data fetched", ['data' => $userData]);

        return (object) [
            'id' => $userData['id'],
            'username' => $userData['username'] ?? null,
            'token' => $tokenData['access_token'],
            'refreshToken' => $tokenData['refresh_token'] ?? null,
            'expiresIn' => $tokenData['expires_in'] ?? null,
        ];
    }

    protected function getTwitchAccessToken(string $code)
    {
        $clientId = config('services.twitch.client_id');
        $clientSecret = config('services.twitch.client_secret');
        $redirectUri = config('services.twitch.redirect');

        $tokenResponse = Http::asForm()->post('https://id.twitch.tv/oauth2/token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirectUri,
        ]);

        if ($tokenResponse->failed()) {
            throw new \Exception('Twitch OAuth2 token request failed');
        }

        $tokenData = $tokenResponse->json();

        // ⬇ Fetch user details using token
        $userResponse = Http::withHeaders([
            'Authorization' => 'Bearer ' . $tokenData['access_token'],
            'Client-Id' => $clientId,
        ])->get('https://api.twitch.tv/helix/users');

        $userData = $userResponse->json()['data'][0];
        Log::debug("Twitch user data fetched", ['data' => $userData]);

        return (object) [
            'id' => $userData['id'], // ✔ Twitch User ID
            'username' => $userData['login'], // ✔ username
            'display_name' => $userData['display_name'] ?? null,
            'token' => $tokenData['access_token'],
            'refreshToken' => $tokenData['refresh_token'] ?? null,
            'expiresIn' => $tokenData['expires_in'] ?? null,
        ];
    }

    protected function generateEncryptedState(string $userId, ?string $questId, Request $request, bool $isSocial = false, ?string $frontendOverride = null, ?string $platform = 'questhub-web'): string
    {
        return Crypt::encrypt(json_encode([
            'user_id' => $userId,
            'quest_id' => $questId,
            'locale' => $this->isLocalhostOrigin($request) ? 'local' : App::getLocale(),
            'is_social' => $isSocial,
            'frontend_override' => $frontendOverride,
            'platform' => $platform,
            'timestamp' => now()->timestamp,
        ]));
    }

    protected function isLocalhostOrigin(Request $request): bool
    {
        return str_contains($request->headers->get('origin', ''), 'localhost');
    }
}
