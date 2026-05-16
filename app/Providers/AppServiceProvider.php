<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use App\Models\PersonalAccessToken;
use App\Models\{Blog, User, ContentItem, Comment, ForumComment, ForumTopic, GameReview, PodcastComment, Stream};
use App\Observers\{AuthorObserver, UserObserver, ContentItemObserver, CommentObserver, ForumCommentObserver, ForumTopicObserver, GameReviewObserver, PodcastCommentObserver, PodcastObserver, StreamObserver};
use App\Services\Storage\StorageContract;
use App\Services\Storage\S3StorageService;
use App\Services\Mail\MailerContract;
use App\Services\Mail\SESMailerService;
use Illuminate\Support\Facades\Event;
use App\Events\{TopicApproved, CommentCreated, VoteReceived, UserRewarded};
use App\Listeners\{AssignAutoBadgeListener, CheckLeagueEligibility};
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Illuminate\Support\Facades\Gate;
use App\Models\Podcast;
use App\Policies\PodcastPolicy;
use App\Policies\PostPolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use PhpOffice\PhpSpreadsheet\Calculation\Statistical\Distributions\F;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bind the storage interface to S3 implementation
        $this->app->bind(StorageContract::class, S3StorageService::class);
        $this->app->bind(MailerContract::class, SESMailerService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // ── Policies ──────────────────────────────────────────────────────────
        Gate::policy(Podcast::class, PodcastPolicy::class);
        Gate::policy(ContentItem::class, PostPolicy::class);
        //

        // ── Morph Map ─────────────────────────────────────────────────────────
        Relation::morphMap([
            'creator' => \App\Models\ContentItem::class,
            'game' => \App\Models\Game::class,
            'tournament' => \App\Models\Tournament::class,
            'community' => \App\Models\ForumTopic::class,
            'author' => \App\Models\Blog::class,
            'podcast' => \App\Models\Podcast::class,
        ]);
        // ──────────────────────────────────────────────────────────────

        // Check if Redis is available, if not fallback to default cache
        $this->configureCacheFallback();

        // Register User Observer
        User::observe(UserObserver::class);
        // creator observers
        ContentItem::observe(ContentItemObserver::class);
        Comment::observe(CommentObserver::class);
        Stream::observe(StreamObserver::class);

        // community observers
        ForumTopic::observe(ForumTopicObserver::class);
        ForumComment::observe(ForumCommentObserver::class);

        //podcast observers
        Podcast::observe(PodcastObserver::class);
        PodcastComment::observe(PodcastCommentObserver::class);

        // author observers
        Blog::observe(AuthorObserver::class);

        // game review observer
        GameReview::observe(GameReviewObserver::class);

        // 

        /*
        |--------------------------------------------------------------------------
        | Auto Badge Event Listeners
        |--------------------------------------------------------------------------
        */
        Event::listen(TopicApproved::class, AssignAutoBadgeListener::class);
        Event::listen(CommentCreated::class, AssignAutoBadgeListener::class);
        Event::listen(VoteReceived::class, AssignAutoBadgeListener::class);
        Event::listen(UserRewarded::class, CheckLeagueEligibility::class);

        /*
        |-----------------------------------END---------------------------------------
        */

        Event::listen(function (SocialiteWasCalled $event) {
            $event->extendSocialite('discord', \SocialiteProviders\Discord\Provider::class);
            $event->extendSocialite(
                'twitter',
                \SocialiteProviders\Twitter\Provider::class,
                \SocialiteProviders\Twitter\Server::class
            );
        });
    }

    /**
     * Configure cache fallback: if Redis is not available, use default cache driver
     */
    protected function configureCacheFallback(): void
    {
        $currentCacheDriver = Config::get('cache.default');

        // Only check if current driver is redis
        if ($currentCacheDriver === 'redis') {
            $redisClient = Config::get('database.redis.client', 'phpredis');
            $redisAvailable = false;

            // First check if the Redis client library/extension is available
            if ($redisClient === 'phpredis') {
                $redisAvailable = extension_loaded('redis') && class_exists('Redis');
            } else {
                // For predis
                $redisAvailable = class_exists('Predis\Client');
            }

            // If Redis extension/client is not available, fallback immediately
            if (!$redisAvailable) {
                $fallbackDriver = env('CACHE_FALLBACK_DRIVER', 'database');
                Config::set('cache.default', $fallbackDriver);

                Log::warning('Redis client/extension is not available, falling back to: ' . $fallbackDriver, [
                    'redis_client' => $redisClient,
                    'fallback_driver' => $fallbackDriver
                ]);
                return;
            }

            // If extension is available, try to connect to Redis server
            try {
                // Test Redis connection using Redis facade (only if extension is available)
                if ($redisClient === 'phpredis') {
                    $redis = new \Redis();
                    $redis->connect(
                        Config::get('database.redis.default.host', '127.0.0.1'),
                        Config::get('database.redis.default.port', 6379),
                        1 // 1 second timeout
                    );
                    if ($password = Config::get('database.redis.default.password')) {
                        $redis->auth($password);
                    }
                    $redis->ping();
                    $redis->close();
                } else {
                    // For predis, test using Laravel's Redis facade
                    \Illuminate\Support\Facades\Redis::connection('default')->ping();
                }

                Log::info('Redis cache is available and connected');
            } catch (\Throwable $e) {
                // Redis server is not available or connection failed, fallback to database cache
                $fallbackDriver = env('CACHE_FALLBACK_DRIVER', 'database');
                Config::set('cache.default', $fallbackDriver);

                Log::warning('Redis server is not available, falling back to: ' . $fallbackDriver, [
                    'error' => $e->getMessage(),
                    'fallback_driver' => $fallbackDriver,
                    'redis_client' => $redisClient
                ]);
            }
        }
    }
}
