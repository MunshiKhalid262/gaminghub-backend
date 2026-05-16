<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

class StreamStartedEvent implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $payload; // public so Echo can access it

    public function __construct(array $payload)
    {
        $this->payload = $payload;
    }

    public function broadcastOn()
    {
        Log::info("Broadcasting on Pusher channel: streams");
        // public channel; switch to PrivateChannel("streams.{$payload['user_id']}") if needed
        return new Channel('streams');
    }

    public function broadcastAs()
    {
        Log::info("Event alias: stream.started");
        return 'stream.started';
    }
}
