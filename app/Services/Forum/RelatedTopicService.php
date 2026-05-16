<?php

namespace App\Services\Forum;

use App\Models\ForumTopic;
use Illuminate\Support\Collection;

class RelatedTopicService
{
    public function getRelatedTopics(
        ForumTopic $topic,
        string $locale,
        int $limit = 10
    ): Collection {
        $tagIds = $topic->tags()->pluck('forum_tags.id');

        if ($tagIds->isEmpty()) {
            return collect();
        }

        /**
         * Fetch topics with count of matching tags
         */
        return ForumTopic::approved()
            ->forLocale($locale)
            ->where('id', '!=', $topic->id)
            ->whereHas('tags', function ($q) use ($tagIds) {
                $q->whereIn('forum_tags.id', $tagIds);
            })
            ->withCount([
                'tags as tag_match_score' => function ($q) use ($tagIds) {
                    $q->whereIn('forum_tags.id', $tagIds);
                }
            ])
            ->with([
                'author.badges',
                'votes:id,user_id,vote,votable_id',
                'images'
            ])
            ->orderByDesc('tag_match_score')
            ->limit($limit)
            ->get();
    }
}
