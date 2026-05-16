<?php

namespace App\Services\Search\Drivers;

use App\Models\Game;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Services\Search\Contracts\SuggestionDriverInterface;

class GameSuggestionDriver implements SuggestionDriverInterface
{
    public function suggest(string $query, string $locale, int $limit = 5): Collection
    {
        $cacheKey = "suggest:game:{$locale}:" . md5($query) . ":{$limit}";
        $defaultLocale = config('translatable.default_locale', 'en');

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($query, $locale, $limit, $defaultLocale) {

            return Game::query()
                ->where('active', true)
                ->whereHas('translations', function ($tq) use ($query, $locale, $defaultLocale) {
                    $tq->where(function ($inner) use ($query, $locale, $defaultLocale) {
                        $inner->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.title')) LIKE ?",
                            ["{$query}%"]
                        );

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
                ->map(function ($game) use ($locale, $defaultLocale) {
                    $literals = $game->translations?->literals;

                    return $literals[$locale]['title']
                        ?? $literals[$defaultLocale]['title']
                        ?? $game->getRawOriginal('title');
                })
                ->filter()
                ->values();
        });
    }
}
