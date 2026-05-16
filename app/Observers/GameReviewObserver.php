<?php

namespace App\Observers;

use App\Models\GameReview;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class GameReviewObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function created(GameReview $review): void
    {
        try {

            // only authenticated users
            if (!$review->user_id) {
                return;
            }

            // optional:
            // only verified reviews count
            if ($review->status !== 'verified') {
                return;
            }

            $this->questService->checkGameReviewQuest(
                $review
            );

        } catch (\Throwable $e) {

            Log::error(
                "Game review quest check failed: {$e->getMessage()}"
            );
        }
    }
}
