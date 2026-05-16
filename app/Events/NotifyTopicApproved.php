<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class NotifyTopicApproved implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $topicData)
    {
        $this->user_id = $userId;

        $this->message = [
            'en' => "Your forum topic \"{$topicData['title']}\" was approved",
            'es' => "Tu tema del foro \"{$topicData['title']}\" fue aprobado",
            'it' => "Il tuo argomento del forum \"{$topicData['title']}\" è stato approvato",
            'ro' => "Subiectul tău de forum \"{$topicData['title']}\" a fost aprobat",
        ];

        $this->data = $topicData;
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'forum.topic.approved';
    }
}
