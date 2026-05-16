<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Collection;

use App\Services\Search\Services\UnifiedSearchManager;

use App\Services\Search\Support\ResultNormalizer;
use App\Services\Search\Support\SearchAggregator;
use App\Services\Search\Support\SearchRanker;
use App\Services\Search\Support\SearchCache;

use App\Services\Search\Drivers\GameSearchDriver;
use App\Services\Search\Drivers\TournamentSearchDriver;
use App\Services\Search\Drivers\PodcastSearchDriver;
use App\Services\Search\Drivers\BlogSearchDriver;
use App\Services\Search\Drivers\ContentItemSearchDriver;
use App\Services\Search\Drivers\ForumTopicSearchDriver;

use App\Services\Search\Drivers\GameSuggestionDriver;
use App\Services\Search\Drivers\TournamentSuggestionDriver;
use App\Services\Search\Drivers\BlogSuggestionDriver;
use App\Services\Search\Drivers\ContentItemSuggestionDriver;
use App\Services\Search\Drivers\ForumTopicSuggestionDriver;

class SearchServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(UnifiedSearchManager::class, function ($app) {

            return new UnifiedSearchManager(
                searchDrivers: collect([
                    'game' => $app->make(GameSearchDriver::class),
                    // 'tournament' => $app->make(TournamentSearchDriver::class),
                    'podcast' => $app->make(PodcastSearchDriver::class),
                    'blog' => $app->make(BlogSearchDriver::class),
                    // 'post' => $app->make(ContentItemSearchDriver::class),
                    // 'community' => $app->make(ForumTopicSearchDriver::class),
                ]),

                suggestionDrivers: collect([
                    $app->make(GameSuggestionDriver::class),
                    // $app->make(TournamentSuggestionDriver::class),
                    $app->make(BlogSuggestionDriver::class),
                    // $app->make(ContentItemSuggestionDriver::class),
                    // $app->make(ForumTopicSuggestionDriver::class),
                ]),

                normalizer: $app->make(ResultNormalizer::class),
                aggregator: $app->make(SearchAggregator::class),
                ranker: $app->make(SearchRanker::class),
                cache: $app->make(SearchCache::class),
            );
        });
    }
}
