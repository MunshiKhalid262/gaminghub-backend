<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class NotifyBlogApproved implements ShouldBroadcastNow
{
    use SerializesModels;

    public string $user_id;
    public array $message;
    public array $data;

    public function __construct(string $userId, $blog)
    {
        $this->user_id = $userId;

        $translations = [
            'en' => "Your article \"{$blog->title}\" has been approved and published!",
            'es' => "¡Tu artículo \"{$blog->title}\" ha sido aprobado y publicado!",
            'it' => "Il tuo articolo \"{$blog->title}\" è stato approvato e pubblicato!",
            'de' => "Ihr Artikel \"{$blog->title}\" wurde genehmigt und veröffentlicht!",
            'fr' => "Votre article \"{$blog->title}\" a été approuvé et publié !",
        ];

        $this->message = $translations;

        $this->data = [
            'blog_id' => $blog->id,
            'title'   => $blog->title,
            'status'  => 'published',
        ];
    }

    public function broadcastOn(): Channel
    {
        return new Channel('user_notify.' . $this->user_id);
    }

    public function broadcastAs(): string
    {
        return 'user.blog.approved';
    }
}
