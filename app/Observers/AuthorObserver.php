<?php

namespace App\Observers;

use App\Models\Blog;
use App\Services\QuestVerificationService;
use Illuminate\Support\Facades\Log;

class AuthorObserver
{
    protected QuestVerificationService $questService;

    public function __construct(QuestVerificationService $questService)
    {
        $this->questService = $questService;
    }

    public function updated(Blog $blog): void
    {
        try {

            Log::info('AuthorObserver triggered', [
                'blog_id' => $blog->id,
                'old_status' => $blog->getOriginal('status'),
                'new_status' => $blog->status,
            ]);

            // only when status becomes published
            if (
                $blog->getOriginal('status') !== 'published' &&
                $blog->status === 'published'
            ) {

                $user = $blog->user;

                if ($user) {
                    $this->questService->checkFirstAuthorPostQuest($user);
                }
            }

        } catch (\Throwable $e) {

            Log::error(
                "First Author Post quest check failed for user {$blog->user_id}: {$e->getMessage()}"
            );
        }
    }
}
