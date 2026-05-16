<?php

namespace App\Observers;

use App\Models\ForumTopic;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class ForumTopicObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(ForumTopic $topic): void
    {
        try {
            $user = $topic->user;
            $this->questService->checkFirstForumPostQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Forum Topic quest check failed for user {$topic->user_id}: {$e->getMessage()}");
        }
    }
}
