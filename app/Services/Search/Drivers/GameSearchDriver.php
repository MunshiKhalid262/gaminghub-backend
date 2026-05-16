<?php

namespace App\Services\Search\Drivers;

use App\Models\Game;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Services\Search\Contracts\SearchDriverInterface;

class GameSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $cacheKey = "search:game:{$locale}:" . md5($query) . ":{$limit}";
        $defaultLocale = config('translatable.default_locale', 'en');

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($query, $locale, $limit, $defaultLocale) {

            return Game::query()
                ->where('active', true)
                ->where(function ($q) use ($query, $locale, $defaultLocale) {

                    // Search in requested locale
                    $q->whereHas('translations', function ($tq) use ($query, $locale) {
                        $tq->where(function ($inner) use ($query, $locale) {
                            $inner->whereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.title')) LIKE ?",
                                ["%{$query}%"]
                            )->orWhereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.description')) LIKE ?",
                                ["%{$query}%"]
                            )->orWhereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.tagline')) LIKE ?",
                                ["%{$query}%"]
                            );
                        });
                    });

                    // Fallback to default locale
                    if ($locale !== $defaultLocale) {
                        $q->orWhereHas('translations', function ($tq) use ($query, $defaultLocale) {
                            $tq->where(function ($inner) use ($query, $defaultLocale) {
                                $inner->whereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.title')) LIKE ?",
                                    ["%{$query}%"]
                                )->orWhereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.description')) LIKE ?",
                                    ["%{$query}%"]
                                )->orWhereRaw(
                                    "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.tagline')) LIKE ?",
                                    ["%{$query}%"]
                                );
                            });
                        });
                    }

                    // Fallback: raw columns for records without translation records
                    $q->orWhere('title', 'LIKE', "%{$query}%")
                        ->orWhere('description', 'LIKE', "%{$query}%")
                        ->orWhere('tagline', 'LIKE', "%{$query}%");
                })
                ->with('translations')
                ->limit($limit)
                ->get()
                ->each(fn($game) => $game->applyTranslations($locale));
        });
    }
}
