<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Http;

class FixTwitchAccounts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'twitch:fix-users';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fix Twitch linked accounts by updating username and provider_id';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $clientId = config('services.twitch.client_id');
        $clientSecret = config('services.twitch.client_secret');

        $accounts = SocialAccount::where('provider', 'twitch')
            ->whereNull('username')
            ->get();

        if ($accounts->isEmpty()) {
            $this->info('No Twitch accounts need fixing.');
            return;
        }

        $this->info("Processing {$accounts->count()} Twitch accounts...");

        foreach ($accounts as $account) {
            try {
                $data = $this->fetchTwitchUser($account->token, $clientId);

                if (!$data) {
                    // Try refreshing token if available
                    if (!empty($account->refresh_token)) {
                        $this->warn("Token expired for {$account->user_id}, attempting refresh...");

                        $newToken = $this->refreshToken($account->refresh_token, $clientId, $clientSecret);

                        if ($newToken) {
                            $account->update([
                                'token' => $newToken->token,
                                'refresh_token' => $newToken->refreshToken
                            ]);

                            $this->info("Token refreshed for {$account->user_id}");

                            $data = $this->fetchTwitchUser($newToken->token, $clientId);
                        }
                    }
                }

                if (!$data) {
                    $this->error("❌ Unable to fetch Twitch data for {$account->user_id} — manual reconnection needed");
                    continue;
                }

                $account->update([
                    'provider_id' => $data['id'],
                    'username' => $data['login'],
                ]);

                $this->info("✔ Updated Twitch username for user {$account->user_id}: {$data['login']}");

            } catch (\Exception $e) {
                $this->error("Error for user {$account->user_id}: {$e->getMessage()}");
            }
        }

        $this->info('Done fixing Twitch accounts.');
    }

    private function fetchTwitchUser($accessToken, $clientId)
    {
        $response = Http::withHeaders([
            'Authorization' => "Bearer {$accessToken}",
            'Client-ID' => $clientId,
        ])->get('https://api.twitch.tv/helix/users');

        if ($response->ok() && !empty($response->json()['data'])) {
            return $response->json()['data'][0];
        }

        return null;
    }

    private function refreshToken($refreshToken, $clientId, $clientSecret)
    {
        $response = Http::asForm()->post('https://id.twitch.tv/oauth2/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
        ]);

        if (!$response->ok()) {
            return null;
        }

        $data = $response->json();

        return (object) [
            'token' => $data['access_token'],
            'refreshToken' => $data['refresh_token'] ?? null,
        ];
    }
}
