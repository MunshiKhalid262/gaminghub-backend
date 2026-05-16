<?php

namespace App\Services;

use App;
use App\Models\{Blog, User, Quest, Stream, ContentItem, Comment, ForumComment, ForumTopic, Podcast, PodcastComment};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Config;
use Throwable;
use App\Events\QuestReadyToClaim;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QuestVerificationService
{
    public function verifyAndClaimAutomated(User $user, Quest $quest, $socialUser): bool
    {
        try {
            // Determine platform and action from quest
            $platform = strtolower($quest->platform);
            $config = $quest->config ?? [];
            $actionType = $config['type'];

            // Instantiate platform service dynamically
            if ($platform === 'discord') {
                $driverClass = App\Services\Platforms\DiscordService::class;
            } elseif ($platform === 'twitter') {
                $driverClass = App\Services\Platforms\TwitterService::class;
            } else {
                throw new \Exception("Unsupported platform: {$platform}");
            }
            $service = app($driverClass);

            // Call unified verification method
            $result = $service->verifyAction(
                $actionType,
                $config,
                $socialUser->getId(),
                $socialUser->token
            );

            Log::info("Verification result for quest #{$quest->id} ({$platform} / {$actionType}): " . ($result ? 'success' : 'failed'));

            return (bool) $result;
        } catch (Throwable $e) {
            Log::error("Quest verification failed for quest #{$quest->id}", [
                'platform' => $quest->platform ?? null,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    public function checkFollowersQuest(User $user)
    {
        $quests = Quest::where('config->type', 'followers_count')->get();

        foreach ($quests as $quest) {
            $min = $quest->config['min_followers'] ?? null;

            if ($min && $user->followers_count >= $min) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFollowingQuest(User $user)
    {
        $quests = Quest::where('config->type', 'following_count')->get();
        Log::info("Found " . count($quests) . " following_count quests to check for user {$user->id}.");

        foreach ($quests as $quest) {
            $min = $quest->config['min_following'] ?? null;

            if ($min && $user->following_count >= $min) {
                Log::info("User {$user->id} meets following_count quest #{$quest->id} requirement ({$user->following_count} >= {$min}).");
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    /**
     * Handle quest completion by user (shared logic)
     */
    private function processQuestCompletion(User $user, Quest $quest)
    {
        // Check using Quest relationship
        $existing = $quest->completions()
            ->where('user_id', $user->id)
            ->first();

        if (!$existing) {
            // Create quest completion
            $quest->completions()->create([
                'user_id' => $user->id,
                'status'  => 'ready_to_claim',
            ]);
            Log::info("User {$user->id} has completed quest #{$quest->id} and it is ready to claim.");
            // Notify the user
            $this->notifyUser($user, $quest);
        }
    }


    private function notifyUser($user, $quest)
    {
        $questData = [
            'id'          => $quest->id,
            'title'       => $quest->getOriginal('title'),
            'description' => $quest->getOriginal('description'),
            'points'      => $quest->points,
        ];
        DB::table('notifications')->insert([
            'id' => Str::uuid(),
            'type' => 'quest.ready_to_claim',
            'notifiable_type' => \App\Models\User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode([
                'message' => "Your quest \"{$questData['title']}\" is ready to claim!",
                'quest' => $questData,
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        event(new QuestReadyToClaim($user->id, $questData));
    }

    public function checkFirstStreamQuest($user)
    {
        if (Stream::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where('config->type', 'first_stream')->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstPostQuest($user)
    {
        if (ContentItem::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_post',
                'module' => 'creator',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstForumPostQuest($user)
    {
        if (ForumTopic::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_post',
                'module' => 'community',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstForumCommentQuest($user)
    {
        if (ForumComment::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_comment',
                'module' => 'community',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstCommentQuest($user)
    {
        if (Comment::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where('config->type', 'first_comment')->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkfirstPodcastCommentQuest($user)
    {
        if (PodcastComment::where('user_id', $user->id)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_comment',
                'module' => 'podcast',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstPodcastPostQuest($user)
    {
        if (Podcast::where('created_by', $user->id)->where('status', Podcast::STATUS_APPROVED)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_post',
                'module' => 'podcast',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkFirstAuthorPostQuest($user)
    {
        if (Blog::where('status', 'published')->where('created_by', $user->id)->count() === 1) {
            $quest = Quest::where([
                'config->type' => 'first_post',
                'module' => 'author',
            ])->first();
            if ($quest) {
                $this->processQuestCompletion($user, $quest);
            }
        }
    }

    public function checkGameReviewQuest($review)
    {
        $user = $review->user;

        $quests = Quest::where('config->type', 'game_review')
            ->where('is_active', true)
            ->get();

        foreach ($quests as $quest) {

            $config = $quest->config ?? [];

            $minRating  = $config['min_rating'] ?? 5;
            $target     = $config['target_count'] ?? 1;

            // Current review must satisfy rating
            if ($review->rating < $minRating) {
                continue;
            }

            // Count distinct reviewed games
            $count = \App\Models\GameReview::query()
                ->where('user_id', $user->id)
                ->where('status', 'verified')
                ->where('rating', '>=', $minRating)
                ->distinct('game_id')
                ->count('game_id');

            if ($count >= $target) {

                $this->processQuestCompletion(
                    $user,
                    $quest
                );
            }
        }
    }
}
