<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyQuestApproved implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, array $questData)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => "Your quest \"{$questData['title']}\" has been approved!",
            'es' => "¡Tu misión \"{$questData['title']}\" ha sido aprobada!",
            'fr' => "Votre quête \"{$questData['title']}\" a été approuvée !",
            'de' => "Ihre Quest \"{$questData['title']}\" wurde genehmigt!",
            'it' => "La tua missione \"{$questData['title']}\" è stata approvata!",
        ];

        $this->message = $translations;

        $this->data = [
            ...$questData,
            'status' => 'approved',
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.quest.approved';
    }
}
