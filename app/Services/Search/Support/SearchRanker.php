<?php

namespace App\Services\Search\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SearchRanker
{
    /**
     * Rank results based on relevance
     */
    public function rank(Collection $results, string $query): Collection
    {
        $query = Str::lower($query);

        return $results
            ->map(function ($item) use ($query) {

                $title = Str::lower($item['title'] ?? '');
                $description = Str::lower($item['description'] ?? '');

                $score = 0;

                // 🔥 Exact match (highest priority)
                if ($title === $query) {
                    $score += 100;
                }

                // 🔥 Starts with match
                if (Str::startsWith($title, $query)) {
                    $score += 50;
                }

                // 🔥 Contains match (title)
                if (Str::contains($title, $query)) {
                    $score += 30;
                }

                // 🔥 Description match
                if (Str::contains($description, $query)) {
                    $score += 10;
                }

                $item['_score'] = $score;

                return $item;
            })
            ->sortByDesc('_score')
            ->values()
            ->map(function ($item) {
                unset($item['_score']); // clean response
                return $item;
            });
    }
}
