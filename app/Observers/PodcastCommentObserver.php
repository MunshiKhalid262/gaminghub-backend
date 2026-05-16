<?php

namespace App\Observers;

use App\Models\PodcastComment;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class PodcastCommentObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(PodcastComment $topic): void
    {
        try {
            $user = $topic->user;
            $this->questService->checkFirstPodcastCommentQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Podcast Comment quest check failed for user {$topic->user_id}: {$e->getMessage()}");
        }
    }
}
