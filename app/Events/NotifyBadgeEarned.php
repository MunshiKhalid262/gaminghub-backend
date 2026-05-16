<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class NotifyBadgeEarned implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $badgeData)
    {
        $this->user_id = $userId;

        $this->message = [
            'en' => "You earned a new badge: {$badgeData['name']}",
            'es' => "Has ganado una nueva insignia: {$badgeData['name']}",
            'it' => "Hai guadagnato un nuovo badge: {$badgeData['name']}",
            'ro' => "Ai câștigat un nou badge: {$badgeData['name']}",
        ];

        $this->data = $badgeData;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.badge.earned';
    }
}

