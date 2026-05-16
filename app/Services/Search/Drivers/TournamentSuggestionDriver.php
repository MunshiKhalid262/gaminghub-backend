<?php

namespace App\Services\Search\Drivers;

use App\Models\Tournament;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SuggestionDriverInterface;

class TournamentSuggestionDriver implements SuggestionDriverInterface
{
    public function suggest(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return Tournament::query()
            ->whereHas('translations', function ($tq) use ($query, $locale, $defaultLocale) {
                $tq->where(function ($inner) use ($query, $locale, $defaultLocale) {
                    $inner->whereRaw(
                        "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.name')) LIKE ?",
                        ["{$query}%"]
                    );

                    if ($locale !== $defaultLocale) {
                        $inner->orWhereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.name')) LIKE ?",
                            ["{$query}%"]
                        );
                    }
                });
            })
            ->with('translations')
            ->limit($limit)
            ->get()
            ->map(function ($tournament) use ($locale, $defaultLocale) {
                $literals = $tournament->translations?->literals;

                return $literals[$locale]['name']
                    ?? $literals[$defaultLocale]['name']
                    ?? $tournament->getRawOriginal('name');
            })
            ->filter()
            ->values();
    }
}
