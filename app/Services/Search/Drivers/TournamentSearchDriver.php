<?php

namespace App\Services\Search\Drivers;

use App\Models\Tournament;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SearchDriverInterface;

class TournamentSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $defaultLocale = config('translatable.default_locale', 'en');

        return Tournament::query()
            ->where(function ($q) use ($query, $locale, $defaultLocale) {

                $q->whereHas('translations', function ($tq) use ($query, $locale) {
                    $tq->where(function ($inner) use ($query, $locale) {
                        $inner->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$locale}.name')) LIKE ?",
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
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.name')) LIKE ?",
                                ["%{$query}%"]
                            )->orWhereRaw(
                                "JSON_UNQUOTE(JSON_EXTRACT(literals, '$.{$defaultLocale}.description')) LIKE ?",
                                ["%{$query}%"]
                            );
                        });
                    });
                }

                // Fallback: raw columns
                $q->orWhere('name', 'LIKE', "%{$query}%")
                    ->orWhere('description', 'LIKE', "%{$query}%");
            })
            ->with(['translations', 'images'])
            ->limit($limit)
            ->get()
            ->each(fn($tournament) => $tournament->applyTranslations($locale));
    }
}
