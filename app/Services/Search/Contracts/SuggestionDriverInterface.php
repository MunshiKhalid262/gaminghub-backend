<?php

namespace App\Services\Search\Contracts;

use Illuminate\Support\Collection;

interface SuggestionDriverInterface
{
    /**
     * Return lightweight suggestions (titles only)
     */
    public function suggest(string $query, string $locale, int $limit = 5): Collection;
}
