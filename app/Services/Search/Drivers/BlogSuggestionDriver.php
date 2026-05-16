<?php

namespace App\Services\Search\Drivers;

use App\Models\Blog;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SuggestionDriverInterface;

class BlogSuggestionDriver implements SuggestionDriverInterface
{
    public function suggest(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return Blog::query()
            ->where('status', 'published')
            ->whereHas('translations', function ($tq) use ($query, $locale, $defaultLocale) {
                $tq->where(function ($inner) use ($query, $locale, $defaultLocale) {
                    // Match requested locale title
                    $inner->whereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.title')) LIKE ?",
                        ["{$query}%"]
                    );

                    // Fallback to default locale if different
                    if ($locale !== $defaultLocale) {
                        $inner->orWhereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.title')) LIKE ?",
                            ["{$query}%"]
                        );
                    }
                });
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->map(function ($blog) use ($locale, $defaultLocale) {
                // Return translated title, fall back to default locale, then raw
                $literals = $blog->translations?->literals;

                return $literals[$locale]['title']
                    ?? $literals[$defaultLocale]['title']
                    ?? $blog->getRawOriginal('title');
            })
            ->filter()
            ->values();
    }
}
