<?php

namespace App\Services\Achievements\Resolvers;

use App\Models\Comment;
use App\Models\ContentItem;
use App\Models\Interaction;
use App\Models\AwardNominee;
use Illuminate\Support\Facades\DB;

class CreatorResolver implements AchievementResolverInterface
{
    public function resolve(string $userId, string $actionType, array $context = []): int|string|null
    {
        return match ($actionType) {

            /**
             * Total content created by user
             */
            'post' => ContentItem::where('user_id', $userId)->count(),

            /**
             * Total likes GIVEN by user
             */
            'like_given' => Interaction::where('user_id', $userId)
                ->where('interactionable_type', ContentItem::class)
                ->where('type', 'like')
                ->count(),

            /**
             * Total likes RECEIVED on user's content
             */
            'got_like' => Interaction::where('interactionable_type', ContentItem::class)
                ->where('type', 'like')
                ->whereHasMorph(
                    'interactionable',
                    [ContentItem::class],
                    fn($q) => $q->where('user_id', $userId)
                )
                ->count(),

            /**
             * Total comments GIVEN by user
             */
            'comment_given' => Comment::where('user_id', $userId)->count(),

            /**
             * Total comments RECEIVED on user's content
             */
            'got_comment' => Comment::whereHas(
                'post',
                fn($q) => $q->where('user_id', $userId)
            )->count(),

            /**
             * Total followers (from user_follows table)
             */
            'follower' => DB::table('user_follows')
                ->where('creator_id', $userId)
                ->count(),

            /**
             * Award wins (ONLY for Creator module)
             */
            'award_win' => AwardNominee::where('is_winner', true)
                ->whereHas('category', fn($q) => $q->where('module_type', 'creator'))
                ->whereHasMorph(
                    'reference',
                    [ContentItem::class],
                    fn($q) => $q->where('user_id', $userId)
                )
                ->count(),

            default => null,
        };
    }

    public function bulkResolve(array $userIds, string $actionType): array
    {
        // Resolve the morph type string once — avoids hardcoding the FQCN in raw SQL
        $contentItemType = (new ContentItem())->getMorphClass();

        return match ($actionType) {

            'post' => DB::table('content_items')
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->select('user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'like_given' => DB::table('interactions')
                ->whereIn('user_id', $userIds)
                ->where('interactionable_type', $contentItemType)
                ->where('type', 'like')
                ->groupBy('user_id')
                ->select('user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            // JOIN interactions → content_items to group by content owner
            'got_like' => DB::table('interactions')
                ->join('content_items', function ($join) use ($contentItemType) {
                    $join->on('interactions.interactionable_id', '=', 'content_items.id')
                        ->where('interactions.interactionable_type', $contentItemType);
                })
                ->where('interactions.type', 'like')
                ->whereIn('content_items.user_id', $userIds)
                ->groupBy('content_items.user_id')
                ->select('content_items.user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'comment_given' => DB::table('comments')
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->select('user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            // JOIN comments → content_items (your resolve() uses ->post relationship)
            'got_comment' => DB::table('comments')
                ->join('content_items', 'comments.content_item_id', '=', 'content_items.id')
                ->whereIn('content_items.user_id', $userIds)
                ->groupBy('content_items.user_id')
                ->select('content_items.user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            'follower' => DB::table('user_follows')
                ->whereIn('creator_id', $userIds)
                ->groupBy('creator_id')
                ->select('creator_id as user_id', DB::raw('COUNT(*) as value'))
                ->get()
                ->pluck('value', 'user_id')
                ->toArray(),

            // award_win uses two nested whereHasMorph — not feasible as a clean
            // bulk JOIN without knowing the award_nominees + categories schema in full.
            // Fall back to per-user resolve() for this action_type.
            'award_win' => $this->bulkResolveAwardWins($userIds),

            default => [],
        };
    }

    // award_win needs two levels of filtering (category.module_type + morphed reference.user_id)
    // A per-user loop is acceptable here since award winners are a small subset of users.
    private function bulkResolveAwardWins(array $userIds): array
    {
        $contentItemType = (new ContentItem())->getMorphClass();

        // One query: join award_nominees → content_items → filter by module_type
        // Adjust table/column names to match your actual award_nominees schema
        return DB::table('award_nominees')
            ->join('award_categories', 'award_nominees.category_id', '=', 'award_categories.id')
            ->join('content_items', function ($join) use ($contentItemType) {
                $join->on('award_nominees.reference_id', '=', 'content_items.id')
                    ->where('award_nominees.reference_type', $contentItemType);
            })
            ->where('award_nominees.is_winner', true)
            ->where('award_categories.module_type', 'creator')
            ->whereIn('content_items.user_id', $userIds)
            ->groupBy('content_items.user_id')
            ->select('content_items.user_id', DB::raw('COUNT(*) as value'))
            ->get()
            ->pluck('value', 'user_id')
            ->toArray();
    }
}
