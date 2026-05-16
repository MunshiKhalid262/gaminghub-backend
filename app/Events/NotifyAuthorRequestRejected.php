<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyAuthorRequestRejected implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $authorRequest)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => 'Your author request has been rejected.',
            'es' => 'Tu solicitud de autor ha sido rechazada.',
            'it' => 'La tua richiesta autore è stata rifiutata.',
            'de' => 'Ihre Autorenanfrage wurde abgelehnt.',
            'fr' => 'Votre demande d’auteur a été rejetée.',
        ];

        $this->message = $translations;

        $this->data = [
            'request_id' => $authorRequest->id,
            'type'       => 'author',
            'status'     => 'rejected',
            'admin_note' => $authorRequest->admin_note,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.author_request.rejected';
    }
}
