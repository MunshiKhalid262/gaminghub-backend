<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyCreatorRequestRejected implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $creatorRequest)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => 'Your creator request has been rejected.',
            'es' => 'Tu solicitud de creador ha sido rechazada.',
            'it' => 'La tua richiesta creator è stata rifiutata.',
            'de' => 'Ihre Creator-Anfrage wurde abgelehnt.',
            'fr' => 'Votre demande de créateur a été rejetée.',
        ];

        $this->message = $translations;

        $this->data = [
            'request_id' => $creatorRequest->id,
            'type'       => 'creator',
            'status'     => 'rejected',
            'admin_note' => $creatorRequest->admin_note,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.creator_request.rejected';
    }
}
