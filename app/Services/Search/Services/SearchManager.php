<?php

namespace App\Services\Search\Services;

use Illuminate\Support\Collection;
use App\Services\Search\Support\SearchCache;
use App\Services\Search\Support\SearchRanker;
use App\Services\Search\Support\SearchAggregator;
use App\Services\Search\Support\ResultNormalizer;

class SearchManager
{
    public function __construct(
        protected array $drivers,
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

        $cacheKey = $this->cache->makeKey('search', $query, $locale, $limit);

        return $this->cache->remember($cacheKey, function () use ($query, $locale, $limit) {

            $results = [];

            foreach ($this->drivers as $type => $driver) {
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
        });
    }
}
