<?php

namespace App\Services;

use App\Models\Blog;
use Illuminate\Database\Eloquent\Builder;

class BlogRecommendationService
{
    /**
     * Fetch paginated related blogs based on:
     * 1. Shared tags
     * 2. Keyword match fallback (title + summary)
     */
    public function getPaginatedRelatedBlogs(Blog $blog, int $perPage, int $page)
    {
        $tagIds = $blog->tags()->pluck('tags.id')->toArray();
        $keywords = $this->extractKeywords($blog->title . ' ' . ($blog->summary ?? ''));

        $query = Blog::with(['images', 'translations', 'tags'])
            ->where('id', '!=', $blog->id)
            ->where('status', 'Published');

        // ---------------------------
        // 1️⃣ Tag-based matching
        // ---------------------------
        if (!empty($tagIds)) {
            $query->where(function (Builder $q) use ($tagIds) {
                $q->whereHas('tags', function ($tagQuery) use ($tagIds) {
                    $tagQuery->whereIn('tags.id', $tagIds);
                });
            });
        }

        // ---------------------------
        // 2️⃣ Keyword fallback (title + summary)
        // Ensure it does NOT include unrelated blogs
        // ---------------------------
        if (!empty($keywords)) {
            $query->orWhere(function (Builder $q) use ($keywords, $blog) {
                $q->where('id', '!=', $blog->id) // ensure no self-match in OR block
                    ->where('status', 'Published')
                    ->where(function ($nested) use ($keywords) {
                        foreach ($keywords as $word) {
                            $nested->orWhere('title', 'LIKE', "%{$word}%")
                                ->orWhere('summary', 'LIKE', "%{$word}%");
                        }
                    });
            });
        }

        // ---------------------------
        // Final Sorting
        // ---------------------------
        $query->orderBy('created_at', 'desc');

        // Pagination
        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Extract keywords from text:
     * - lowercased
     * - stop-words removed
     * - unique words
     * - length > 2
     */
    private function extractKeywords(string $text): array
    {
        $text = strtolower($text);
        $words = preg_split('/\s+/', $text);

        $stopWords = [
            'the',
            'is',
            'and',
            'in',
            'of',
            'at',
            'a',
            'to',
            'for',
            'with',
            'on',
            'from',
            'by',
            'an',
            'as',
            'it',
            'be',
            'this'
        ];

        $filtered = array_filter($words, function ($word) use ($stopWords) {
            return strlen($word) > 2 && !in_array($word, $stopWords);
        });

        return array_values(array_unique($filtered));
    }
}
