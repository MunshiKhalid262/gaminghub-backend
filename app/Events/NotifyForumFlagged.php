<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class NotifyForumFlagged implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $flagData)
    {
        $this->user_id = $userId;

        $this->message = [
            'en' => "Your topic was flagged for review",
            'es' => "Tu tema fue marcado para revisión",
            'it' => "Il tuo argomento è stato segnalato per la revisione",
            'ro' => "Subiectul tău a fost semnalat pentru revizuire",
        ];

        $this->data = $flagData;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'forum.topic.flagged';
    }
}
