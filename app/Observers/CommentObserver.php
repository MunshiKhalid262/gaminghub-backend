<?php

namespace App\Observers;

use App\Models\Comment;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class CommentObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(Comment $comment): void
    {
        try {
            $user = $comment->user;
            $this->questService->checkFirstCommentQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Comment quest check failed for user {$comment->user_id}: {$e->getMessage()}");
        }
    }
}
