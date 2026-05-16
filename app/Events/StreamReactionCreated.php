<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

class StreamReactionCreated implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $reaction;

    public function __construct($reaction)
    {
        $this->reaction = $reaction;
    }

    public function broadcastOn()
    {
        Log::info("Broadcasting StreamReactionCreated on channel: stream.{$this->reaction->stream_id}");
        return new Channel("stream.{$this->reaction->stream_id}");
    }

    public function broadcastAs()
    {
        Log::info("Event alias: reaction.created");
        return 'reaction.created';
    }
}
