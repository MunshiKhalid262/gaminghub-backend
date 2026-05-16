<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

class StreamPollVoteCreated implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $vote;

    public function __construct($vote)
    {
        $this->vote = $vote;
    }

    public function broadcastOn()
    {
        $streamId = $this->vote['stream_id'] ?? null;
        Log::info("Broadcasting StreamPollVoteCreated on channel: stream.{$streamId}");
        return new Channel("stream.{$streamId}");
    }

    public function broadcastAs()
    {
        Log::info("Event alias: poll.vote");
        return 'poll.vote';
    }
}
