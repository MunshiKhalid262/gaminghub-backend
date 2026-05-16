<?php

namespace App\Services\Search\Support;

use Illuminate\Support\Collection;

class SearchAggregator
{
    /**
     * Merge results from multiple drivers
     */
    public function aggregate(array $results): Collection
    {
        return collect($results)
            ->flatten(1) // flatten collections
            ->filter()   // remove nulls
            ->values();
    }
}
