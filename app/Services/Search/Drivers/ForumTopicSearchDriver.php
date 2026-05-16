<?php

namespace App\Services\Search\Drivers;

use App\Models\ForumTopic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use App\Services\Search\Contracts\SearchDriverInterface;

class ForumTopicSearchDriver implements SearchDriverInterface
{
    public function search(string $query, string $locale, int $limit = 5): Collection
    {
        $cacheKey = "search:forum:{$locale}:" . md5($query) . ":{$limit}";

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($query, $locale, $limit) {

            return ForumTopic::query()
                ->approved()
                ->forLocale($locale)
                ->where(function ($q) use ($query) {
                    $q->where('title', 'LIKE', "%{$query}%")
                        ->orWhere('body', 'LIKE', "%{$query}%");
                })
                ->limit($limit)
                ->get();
        });
    }
}
