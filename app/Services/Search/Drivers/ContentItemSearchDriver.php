<?php

namespace App\Services\Search\Drivers;

use App\Models\ContentItem;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SearchDriverInterface;

class ContentItemSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return ContentItem::query()
            ->where(function ($q) use ($query, $locale, $defaultLocale) {

                // Search in requested locale
                $q->whereHas('translations', function ($tq) use ($query, $locale) {
                    $tq->where(function ($inner) use ($query, $locale) {
                        $inner->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.description')) LIKE ?",
                            ["%{$query}%"]
                        );
                    });
                });

                // Fallback to default locale
                if ($locale !== $defaultLocale) {
                    $q->orWhereHas('translations', function ($tq) use ($query, $defaultLocale) {
                        $tq->where(function ($inner) use ($query, $defaultLocale) {
                            $inner->whereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.description')) LIKE ?",
                                ["%{$query}%"]
                            );
                        });
                    });
                }

                // Fallback: raw columns for records without translation records
                $q->orWhere('description', 'LIKE', "%{$query}%");
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->each(fn($item) => $item->applyTranslations($locale));
    }
}
