<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\App;

class QuestReadyToClaim implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $questData)
    {
        $this->user_id = $userId;

        // Localized strings
        $translations = [
            'en' => "Your quest \"{$questData['title']}\" is ready to claim!",
            'es' => "¡Tu misión \"{$questData['title']}\" está lista para reclamar!",
        ];

        // Pick translation or fallback to English
        $this->message = $translations;

        $this->data = $questData;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.ready_to_claim';
    }
}
