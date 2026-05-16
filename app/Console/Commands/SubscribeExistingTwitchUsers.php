<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\SocialAccount;
use App\Services\Twitch\TwitchService;
use Log;

class SubscribeExistingTwitchUsers extends Command
{
    protected $signature = 'twitch:subscribe-existing';
    protected $description = 'Subscribe all existing Twitch-linked users to EventSub stream.online/offline';

    protected $twitch;

    public function __construct(TwitchService $twitch)
    {
        parent::__construct();
        $this->twitch = $twitch;
    }

    public function handle()
    {
        $accounts = SocialAccount::where('provider', 'twitch')->get();

        if ($accounts->isEmpty()) {
            $this->info("No existing Twitch accounts found.");
            return 0;
        }

        $this->info("Found {$accounts->count()} Twitch accounts. Subscribing...");

        foreach ($accounts as $acc) {
            try {
                $this->twitch->subscribeToStreamEvents($acc->provider_id);

                $this->info("✓ Subscribed Twitch user: {$acc->provider_id}");
                Log::info("EventSub subscribed for Twitch user {$acc->provider_id}");
            } catch (\Exception $e) {
                $this->error("✗ Failed for {$acc->provider_id}: " . $e->getMessage());
                Log::error("EventSub subscription failed for {$acc->provider_id}: " . $e->getMessage());
            }
        }

        $this->info("Completed EventSub subscription for all users.");
        return 0;
    }
}
