<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyCreatorRequestApproved implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $creatorRequest)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => 'Your creator request has been approved.',
            'es' => 'Tu solicitud de creador ha sido aprobada.',
            'it' => 'La tua richiesta creator è stata approvata.',
            'de' => 'Ihre Creator-Anfrage wurde genehmigt.',
            'fr' => 'Votre demande de créateur a été approuvée.',
        ];

        $this->message = $translations;

        $this->data = [
            'request_id' => $creatorRequest->id,
            'type'       => 'creator',
            'status'     => 'approved',
            'admin_note' => $creatorRequest->admin_note,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.creator_request.approved';
    }
}
