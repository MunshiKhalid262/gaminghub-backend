<?php

namespace App\Services\Search\Drivers;

use App\Models\Podcast;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SearchDriverInterface;

class PodcastSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return Podcast::query()
            ->where(function ($q) use ($query, $locale, $defaultLocale) {

                $q->whereHas('translations', function ($tq) use ($query, $locale) {
                    $tq->where(function ($inner) use ($query, $locale) {
                        $inner->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.title')) LIKE ?",
                            ["%{$query}%"]
                        )->orWhereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.description')) LIKE ?",
                            ["%{$query}%"]
                        );
                    });
                });

                if ($locale !== $defaultLocale) {
                    $q->orWhereHas('translations', function ($tq) use ($query, $defaultLocale) {
                        $tq->where(function ($inner) use ($query, $defaultLocale) {
                            $inner->whereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.title')) LIKE ?",
                                ["%{$query}%"]
                            )->orWhereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.description')) LIKE ?",
                                ["%{$query}%"]
                            );
                        });
                    });
                }

                $q->orWhere('title', 'LIKE', "%{$query}%")
                    ->orWhere('description', 'LIKE', "%{$query}%");
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->each(fn($podcast) => $podcast->applyTranslations($locale));
    }
}
