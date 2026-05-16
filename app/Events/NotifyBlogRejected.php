<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyBlogRejected implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $blog)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => "Your article \"{$blog->title}\" has been rejected.",
            'es' => "Tu artículo \"{$blog->title}\" ha sido rechazado.",
            'it' => "Il tuo articolo \"{$blog->title}\" è stato rifiutato.",
            'de' => "Ihr Artikel \"{$blog->title}\" wurde abgelehnt.",
            'fr' => "Votre article \"{$blog->title}\" a été rejeté.",
        ];

        $this->message = $translations;

        $this->data = [
            'blog_id' => $blog->id,
            'title'   => $blog->title,
            'status'  => 'rejected',
            'rejection_note' => $blog->rejection_note,
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.blog.rejected';
    }
}
