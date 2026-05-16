<?php

namespace App\Services\Search\Services;

use Illuminate\Support\Collection;
use App\Services\Search\Support\SearchCache;
use App\Services\Search\Support\SearchRanker;
use App\Services\Search\Support\SearchAggregator;
use App\Services\Search\Support\ResultNormalizer;

class UnifiedSearchManager
{
    public function __construct(
        protected Collection $searchDrivers,
        protected Collection $suggestionDrivers,
        protected ResultNormalizer $normalizer,
        protected SearchAggregator $aggregator,
        protected SearchRanker $ranker,
        protected SearchCache $cache
    ) {}

    public function search(string $query, string $locale, int $limit = 20): Collection
    {
        if (empty($query)) {
            return collect();
        }


        $isSuggestion = strlen($query) < 3;

        $cacheKey = $this->cache->makeKey(
            $isSuggestion ? 'suggest' : 'search',
            $query,
            $locale,
            $limit
        );

        return $this->cache->remember($cacheKey, function () use ($query, $locale, $limit, $isSuggestion) {

            if ($isSuggestion) {
                return $this->handleSuggestions($query, $locale, $limit);
            }

            return $this->handleSearch($query, $locale, $limit);
        });
    }

    protected function handleSuggestions(string $query, string $locale, int $limit): Collection
    {
        $results = collect();

        foreach ($this->suggestionDrivers as $driver) {
            $results = $results->merge(
                $driver->suggest($query, $locale, 5)
            );
        }

        return $results
            ->filter()
            ->unique()
            ->take($limit)
            ->values()
            ->map(fn($title) => [
                'title' => $title,
                'type' => 'suggestion'
            ]);
    }

    protected function handleSearch(string $query, string $locale, int $limit): Collection
    {
        $results = [];

        foreach ($this->searchDrivers as $type => $driver) {
            $models = $driver->search($query, $locale, 5);

            $results[] = $models->map(
                fn($model) =>
                $this->normalizer->normalize($model, $type)
            );
        }

        $merged = $this->aggregator->aggregate($results);

        return $this->ranker
            ->rank($merged, $query)
            ->take($limit)
            ->values();
    }
}
