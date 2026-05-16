<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

class StreamPollCreated implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $poll;

    public function __construct($poll)
    {
        $this->poll = $poll;
    }

    public function broadcastOn()
    {
        Log::info("Broadcasting StreamPollCreated on channel: stream.{$this->poll->stream_id}");
        return new Channel("stream.{$this->poll->stream_id}");
    }

    public function broadcastAs()
    {
        Log::info("Event alias: poll.created");
        return 'poll.created';
    }
}
