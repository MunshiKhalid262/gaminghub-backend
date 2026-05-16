<?php

namespace App\Services\Search\Support;

use Illuminate\Support\Facades\Cache;

class SearchCache
{
    protected int $ttl = 60; // seconds (adjust as needed)

    public function remember(string $key, callable $callback)
    {
        return Cache::remember($key, $this->ttl, $callback);
    }

    public function makeKey(string $prefix, string $query, string $locale, int $limit = 0): string
    {
        return sprintf(
            '%s:%s:%s:%s',
            $prefix,
            md5($query),
            $locale,
            $limit
        );
    }
}
