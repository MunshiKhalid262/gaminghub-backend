<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\App;

class NotifyStreamStarted implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $streamData)
    {
        $this->user_id = $userId;

        // English + Spanish translations
        $translations = [
            'en' => "Your followed streamer \"{$streamData['streamer_name']}\" has started a new stream!",
            'es' => "¡El streamer que sigues \"{$streamData['streamer_name']}\" ha iniciado una nueva transmisión!",
        ];
        // Choose message based on locale (fallback to EN)
        $this->message = $translations;

        $this->data = $streamData;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.stream.started';
    }
}
