<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyAuthorRequestApproved implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $authorRequest)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => 'Your author request has been approved.',
            'es' => 'Tu solicitud de autor ha sido aprobada.',
            'it' => 'La tua richiesta autore è stata approvata.',
            'de' => 'Ihre Autorenanfrage wurde genehmigt.',
            'fr' => 'Votre demande d’auteur a été approuvée.',
        ];

        $this->message = $translations;

        $this->data = [
            'request_id' => $authorRequest->id,
            'type'       => 'author',
            'status'     => 'approved',
            'admin_note' => $authorRequest->admin_note,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.author_request.approved';
    }
}
