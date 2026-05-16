<?php

namespace App\Observers;

use App\Models\ForumComment;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class ForumCommentObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(ForumComment $comment): void
    {
        try {
            $user = $comment->user;
            $this->questService->checkFirstForumCommentQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Forum Comment quest check failed for user {$comment->user_id}: {$e->getMessage()}");
        }
    }
}
