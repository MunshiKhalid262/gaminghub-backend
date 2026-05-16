<?php

namespace App\Observers;

use App\Models\ContentItem;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class ContentItemObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(ContentItem $post): void
    {
        try {
            $user = $post->created_by; // via relationship
            $this->questService->checkFirstPostQuest($user);
        } catch (\Throwable $e) {
            Log::error("First Post quest check failed for user {$post->user_id}: {$e->getMessage()}");
        }
    }
}
