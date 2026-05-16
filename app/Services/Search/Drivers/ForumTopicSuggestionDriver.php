<?php

namespace App\Services\Search\Drivers;

use App\Models\ForumTopic;
use Illuminate\Support\Collection;
use App\Services\Search\Contracts\SuggestionDriverInterface;

class ForumTopicSuggestionDriver implements SuggestionDriverInterface
{
    public function suggest(string $query, string $locale, int $limit = 5): Collection
    {
        return ForumTopic::query()
            ->approved()
            ->forLocale($locale)
            ->where('title', 'LIKE', "{$query}%")
            ->limit($limit)
            ->pluck('title')
            ->filter()
            ->values();
    }
}
