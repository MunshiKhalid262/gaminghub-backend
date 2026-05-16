<?php

namespace App\Observers;

use App\Models\Podcast;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class PodcastObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(Podcast $topic): void
    {
        try {
            $user = $topic->user;
            $this->questService->checkFirstPodcastPostQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Podcast Post quest check failed for user {$topic->user_id}: {$e->getMessage()}");
        }
    }
}
