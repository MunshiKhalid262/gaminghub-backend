<?php

namespace App\Services\Achievements\Resolvers;

use App\Models\Podcast;
use App\Models\PodcastComment;
use App\Models\PodcastLike;
use App\Models\AwardNominee;
use Illuminate\Support\Facades\DB;

class PodcastResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {

            /**
             * Total approved podcasts created by user
             */
            'post' => Podcast::where('user_id', $userId)
                ->where('status', 'approved')
                ->count(),

            /**
             * Likes GIVEN by user
             */
            'like_given' => PodcastLike::where('user_id', $userId)->count(),

            /**
             * Likes RECEIVED on user's approved podcasts
             */
            'got_like' => PodcastLike::whereHas(
                'podcast',
                fn($q) => $q->where('user_id', $userId)
                    ->where('status', 'approved')
            )->count(),

            /**
             * Comments GIVEN by user
             */
            'comment_given' => PodcastComment::where('user_id', $userId)->count(),

            /**
             * Comments RECEIVED on user's approved podcasts
             */
            'got_comment' => PodcastComment::whereHas(
                'podcast',
                fn($q) => $q->where('user_id', $userId)
                    ->where('status', 'approved')
            )->count(),

            /**
             * Award wins for Podcast module
             */
            'award_win' => AwardNominee::where('is_winner', true)
                ->whereHas('category', fn($q) => $q->where('module_type', 'podcast'))
                ->whereHasMorph(
                    'reference',
                    [Podcast::class],
                    fn($q) => $q->where('user_id', $userId)
                )
                ->count(),

            default => null,
        };
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        $podcastType = (new Podcast())->getMorphClass();

        return match ($actionType) {

            'post' => DB::table('podcasts')
                ->whereIn('created_by', $userIds)
                ->where('status', 'approved')
                ->groupBy('created_by')
                ->select('created_by as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'like_given' => DB::table('podcast_likes')
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->select('user_id as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'got_like' => DB::table('podcast_likes')
                ->join('podcasts', 'podcast_likes.podcast_id', '=', 'podcasts.id')
                ->whereIn('podcasts.created_by', $userIds)
                ->where('podcasts.status', 'approved')
                ->groupBy('podcasts.created_by')
                ->select('podcasts.created_by as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'comment_given' => DB::table('podcast_comments')
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->select('user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'got_comment' => DB::table('podcast_comments')
                ->join('podcasts', 'podcast_comments.podcast_id', '=', 'podcasts.id')
                ->whereIn('podcasts.created_by', $userIds)
                ->where('podcasts.status', 'approved')
                ->groupBy('podcasts.created_by')
                ->select('podcasts.created_by as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'award_win' => DB::table('award_nominees')
                ->join('award_categories', 'award_nominees.award_category_id', '=', 'award_categories.id')
                ->join('podcasts', function ($join) use ($podcastType) {
                    $join->on('award_nominees.reference_id', '=', 'podcasts.id')
                        ->where('award_nominees.reference_type', $podcastType);
                })
                ->where('award_nominees.is_winner', true)
                ->where('award_categories.module_type', 'podcast')
                ->whereIn('podcasts.created_by', $userIds)
                ->groupBy('podcasts.created_by')
                ->select('podcasts.created_by as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            default => [],
        };
    }
}
