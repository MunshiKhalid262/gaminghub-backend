<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

class StreamCommentCreated implements ShouldBroadcastNow
{
    use Dispatchable, SerializesModels;

    public $comment; // Eloquent model instance

    public function __construct($comment)
    {
        $this->comment = $comment;
    }

    public function broadcastOn()
    {
        Log::info("Broadcasting StreamCommentCreated on channel: stream.{$this->comment->stream_id}");
        return new Channel("stream.{$this->comment->stream_id}");
    }

    public function broadcastAs()
    {
        Log::info("Event alias: comment.created");
        return 'comment.created';
    }
}
