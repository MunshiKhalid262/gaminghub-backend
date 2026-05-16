<?php

namespace App\Services\Search\Drivers;

use App\Models\ContentItem;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SuggestionDriverInterface;

class ContentItemSuggestionDriver implements SuggestionDriverInterface
{
    public function suggest(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return ContentItem::query()
            ->whereHas('translations', function ($tq) use ($query, $locale, $defaultLocale) {
                $tq->where(function ($inner) use ($query, $locale, $defaultLocale) {
                    $inner->whereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.description')) LIKE ?",
                        ["{$query}%"]
                    );

                    if ($locale !== $defaultLocale) {
                        $inner->orWhereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.description')) LIKE ?",
                            ["{$query}%"]
                        );
                    }
                });
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->map(function ($item) use ($locale, $defaultLocale) {
                $literals = $item->translations?->literals;

                return $literals[$locale]['description']
                    ?? $literals[$defaultLocale]['description']
                    ?? $item->getRawOriginal('description');
            })
            ->filter()
            ->values();
    }
}
