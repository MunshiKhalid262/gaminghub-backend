<?php

namespace App\Services\Search\Services;

use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SuggestionDriverInterface;
use App\Services\Search\Support\SearchCache;

class SuggestionManager
{
    /**
     * @param SuggestionDriverInterface[] $drivers
     */
    public function __construct(
        protected array $drivers,
        protected SearchCache $cache
    ) {}

    /**
     * Get autocomplete suggestions
     */
    public function suggest(string $query, string $locale, int $limit = 10): Collection
    {
        if (empty($query)) {
            return collect();
        }

        $cacheKey = $this->cache->makeKey('suggest', $query, $locale, $limit);

        return $this->cache->remember($cacheKey, function () use ($query, $locale, $limit) {

            $results = collect();

            foreach ($this->drivers as $driver) {
                $results = $results->merge(
                    $driver->suggest($query, $locale, 5) // limit per driver
                );
            }

            return $results
                ->filter()
                ->unique()
                ->take($limit)
                ->values()
                ->map(fn($title) => [
                    'title' => $title,
                    'type' => 'suggestion',
                ]);
        });
    }
}
