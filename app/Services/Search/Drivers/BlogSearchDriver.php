<?php

namespace App\Services\Search\Drivers;

use App\Models\Blog;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SearchDriverInterface;

class BlogSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return Blog::query()
            ->where('status', 'published')
            ->where(function ($q) use ($query, $locale, $defaultLocale) {

                // Search in translations table for requested locale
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

                // Fallback: search in translations table for default locale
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

                // Fallback: search raw columns if no translation record exists
                $q->orWhere('title', 'LIKE', "%{$query}%")
                    ->orWhere('summary', 'LIKE', "%{$query}%");
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->each(fn($blog) => $blog->applyTranslations($locale));
    }
}
