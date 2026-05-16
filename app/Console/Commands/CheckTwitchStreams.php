<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\SocialAccount;
use App\Services\Twitch\TwitchService;
use App\Events\StreamStartedEvent;
use App\Events\StreamStoppedEvent;

class CheckTwitchStreams extends Command
{
    protected $signature = 'streams:check';
    protected $description = 'Detect Twitch streams go-live/stop status';

    protected $twitch;

    public function __construct(TwitchService $twitch)
    {
        parent::__construct();
        $this->twitch = $twitch;
    }

    public function handle()
    {
        $accounts = SocialAccount::where('provider', 'twitch')
            ->whereNotNull('provider_id')
            ->whereHas('user', function ($q) {
                $q->where('is_live', true);
            })
            ->get();

        if ($accounts->isEmpty()) {
            return Command::SUCCESS;
        }

        $providerIds = $accounts->pluck('provider_id')->toArray();

        // ➜ Batch Request for all users at once!
        $streams = collect($this->twitch->getLiveStreams($providerIds));

        foreach ($accounts as $account) {
            $user = $account->user;

            // lookup stream
            $stream = $streams->firstWhere('user_id', $account->provider_id);

            if ($stream) {
                $this->handleStreamOnline($user, $account, $stream);
            } else {
                $this->handleStreamOffline($user, $account);
            }
        }

        return Command::SUCCESS;
    }

    private function handleStreamOnline($user, $account, $stream)
    {
        if (!$user->twitch_is_live) {
            $user->update([
                'twitch_is_live' => true,
                'twitch_stream_id' => $stream['id'],
            ]);

            event(new StreamStartedEvent([
                'user_id' => $user->id,
                'username' => $account->username,
                'stream' => $stream
            ]));
        }
    }

    private function handleStreamOffline($user, $account)
    {
        if ($user->twitch_is_live) {
            $streamId = $user->twitch_stream_id;

            $user->update([
                'twitch_is_live' => false,
                'twitch_stream_id' => null
            ]);

            event(new StreamStoppedEvent([
                'user_id' => $user->id,
                'username' => $account->username,
                'stream_id' => $streamId
            ]));
        }
    }
}
