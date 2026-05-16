<?php

namespace App\Services\Search\Contracts;

use Illuminate\Support\Collection;

interface SearchDriverInterface
{
    /**
     * Perform full search for a module
     *
     * @param string $query
     * @param string $locale
     * @param int $limit
     * @return Collection
     */
    public function search(string $query, string $locale, int $limit = 5): Collection;
}
