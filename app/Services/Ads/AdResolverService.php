<?php

namespace App\Services\Ads;

use App\Models\Ad;
use App\Models\AdImpression;
use App\Models\Blog;
use App\Models\ForumTopic;
use App\Models\UserAdState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;
use Illuminate\Support\Facades\App;

class AdResolverService
{
    public function __construct(
        protected S3StorageService $storage
    ) {}
    /* =====================================================
        CACHE CONFIG
    ===================================================== */

    protected int $stateTtl = 600;     // seconds
    protected int $viewLockTtl = 10;   // seconds
    protected int $adsMappingTtl = 300; // seconds

    /* =====================================================
        PUBLIC API
    ===================================================== */

    public function getForBlog(string $blogId): array
    {
        $cacheKey = "ads:banner:blog:{$blogId}";

        return Cache::remember($cacheKey, $this->adsMappingTtl, function () use ($blogId) {
            return Ad::query()
                ->where('type', 'banner')
                ->where('status', true)
                ->whereHas(
                    'mappings',
                    fn($q) =>
                    $q->where('mappable_id', $blogId)
                        ->where('mappable_type', Blog::class)
                        ->where('is_active', true)
                )
                ->with([
                    'mappings' => fn($q) =>
                    $q->where('mappable_id', $blogId)
                        ->orderBy('sequence')
                ])
                ->get()
                ->sortBy(fn($ad) => $ad->mappings[0]->sequence)
                ->values()
                ->map(function ($ad) {
                    $this->applyAdTranslations($ad);
                    $mapping = $ad->mappings[0];

                    return [
                        'id' => $ad->id,
                        'type' => $ad->type,
                        'title' => $ad->title,
                        'description' => $ad->description,
                        'media_type' => $ad->media_type,
                        'redirect_url' => $ad->redirect_url,
                        'media_url' => $this->storage->presignedDownloadUrl($ad->media_url, config('app.aws_temp_url_expires')),
                        'sequence' => $mapping->sequence,
                        'position' => $ad->position,

                        // 👇 optimized override logic
                        'ad_interval' => $mapping->custom_ad_interval > 0
                            ? (int) $mapping->custom_ad_interval
                            : (int) $ad->ad_interval,
                    ];
                })
                ->toArray();
        });
    }

    public function resolveForBlog(
        string $blogId,
        string $adType,
        ?string $userId,
        ?string $visitorId,
        ?string $trigger = null,
        ?string $position = null
    ): ?array {
        Log::debug('[ADS] Resolve start', ['data' => compact(
            'blogId',
            'adType',
            'userId',
            'visitorId',
            'trigger'
        )]);
        if (!$userId && !$visitorId) {
            Log::warning('[ADS] No userId or visitorId → abort');
            return null;
        }

        $ads = $this->getMappedAds($blogId, $adType, $position);

        if ($ads->isEmpty()) {
            Log::warning('[ADS] No mapped ads found', ['data' => compact(
                'blogId',
                'adType'
            )]);
            return null;
        }

        Log::debug('[ADS] Ads found', ['data' => [
            'count' => $ads->count(),
            'ad_ids' => $ads->pluck('id'),
        ]]);

        $state = $this->getUserState($blogId, $adType, $position, $userId, $visitorId);

        Log::debug('[ADS] User state loaded', ['data' => [
            'state_id' => $state->id,
            'current_sequence' => $state->current_sequence,
            'last_seen_at' => $state->last_seen_at,
            'skipped_at' => $state->skipped_at,
        ]]);

        if ($adType === 'interstitial' && !$this->canShowInterstitial($state, $ads, $trigger)) {
            Log::info('[ADS] Interstitial ad cannot be shown due to skip behavior', ['data' => [
                'state_id' => $state->id,
                'skipped_at' => $state->skipped_at,
            ]]);
            return null;
        }

        $resolvedAd = $this->resolveSequence($ads, $state, $position, $adType);

        if (!$resolvedAd) {
            Log::warning('[ADS] resolveSequence returned null');
            return null;
        }

        Log::debug('[ADS] Resolved ad', ['data' => [
            'ad_id' => $resolvedAd->id,
            'sequence' => $resolvedAd->mappings->first()->sequence,
        ]]);

        $this->persistView($resolvedAd, $blogId, $userId, $visitorId);
        $index = $ads->search(fn($ad) => $ad->id === $resolvedAd->id);

        if ($index === false) {
            Log::error('[ADS] Resolved ad not found in ads list', [
                'ad_id' => $resolvedAd->id,
            ]);
            $index = 0;
        }

        $prevSequence = $state->current_sequence;

        $this->updateState($state, $resolvedAd, $index);

        Log::debug('[ADS] Rotation summary', ['data' => [
            'type' => $adType,
            'prev_sequence' => $prevSequence,
            'next_sequence' => $index + 1,
            'ads_count' => $ads->count(),
        ]]);

        return $this->formatResponse($resolvedAd);
    }

    /* =====================================================
        CORE HELPERS
    ===================================================== */

    protected function getMappedAds(string $blogId, string $type, ?string $position = null)
    {
        $locale = App::getLocale();
        $cacheKey = implode(':', [
            'ads',
            'mapped',
            'blog',
            $blogId,
            $type,
            $position ?? 'none',
            $locale
        ]);
        // $cacheKey = "ads:mapped:blog:{$blogId}:{$type}:" . ($position ?? 'none');

        if (Cache::has($cacheKey)) {
            Log::debug('[ADS] Ads cache HIT', ['data' => compact('cacheKey')]);
        } else {
            Log::debug('[ADS] Ads cache MISS', ['data' => compact('cacheKey')]);
        }

        $ads = Cache::remember($cacheKey, $this->adsMappingTtl, function () use ($blogId, $type, $position) {
            Log::debug('[ADS] Querying ads from DB', ['data' => compact('blogId', 'type')]);

            $ads = Ad::query()
                ->where('type', $type)
                ->where('status', true)
                ->when(
                    $type === 'banner' && $position,
                    fn($q) =>
                    $q->where('position', $position)
                )
                ->whereHas('mappings', function ($q) use ($blogId) {
                    $q->where('mappable_id', $blogId)
                        ->where('mappable_type', Blog::class)
                        ->where('is_active', true);
                })
                ->with(['mappings' => function ($q) use ($blogId) {
                    $q->where('mappable_id', $blogId)
                        ->orderBy('sequence');
                }])
                ->get()
                ->sortBy(fn($ad) => $ad->mappings->first()->sequence)
                ->values();

            Log::debug('[ADS] DB ads result', ['data' => [
                'count' => $ads->count(),
                'ad_ids' => $ads->pluck('id'),
            ]]);

            return $ads;
        });

        // critical safety
        if ($ads->isEmpty()) {
            Log::warning('[ADS] Empty ads cached – invalidating', [
                'blogId' => $blogId,
                'type' => $type,
            ]);
            Cache::forget($cacheKey);
        }

        return $ads;
    }


    protected function getUserState(
        string $blogId,
        string $type,
        ?string $position,
        ?string $userId,
        ?string $visitorId
    ): UserAdState {
        $cacheKey = $this->stateCacheKey($blogId, $type, $position, $userId, $visitorId);

        if ($stateId = Cache::get($cacheKey)) {
            Log::debug('[ADS] State cache HIT', ['data' => compact('cacheKey')]);

            $state = UserAdState::find($stateId);

            if ($state instanceof UserAdState) {
                return $state;
            }

            Log::warning('[ADS] Invalid state cache value', ['data' => [
                'cache_key'    => $cacheKey,
                'cached_value' => $stateId,
            ]]);

            // Cache was stale, remove it
            Cache::forget($cacheKey);
        }
        Log::debug('[ADS] State cache MISS', ['data' => compact('cacheKey')]);

        $state = UserAdState::where([
            'mappable_id' => $blogId,
            'mappable_type' => Blog::class,
            'ad_type' => $type,
            'position' => $position,
            'user_id' => $userId,
            'visitor_id' => $visitorId,
        ])->orderBy('created_at')
            ->first();

        if (!$state) {
            $state = UserAdState::create([
                'id' => Str::uuid(),
                'mappable_id' => $blogId,
                'mappable_type' => Blog::class,
                'ad_type' => $type,
                'position' => $position,
                'user_id' => $userId,
                'visitor_id' => $visitorId,
                'current_sequence' => 1,
            ]);
        }


        Cache::put($cacheKey, $state->id, $this->stateTtl);

        return $state;
    }

    // protected function resolveSequence($ads, UserAdState $state)
    // {
    //     $currentIndex = $state->current_sequence - 1;
    //     $ad = $ads[$currentIndex] ?? null;

    //     Log::debug('[ADS] resolveSequence', ['data' => [
    //         'current_index' => $currentIndex,
    //         'ad_found' => $ad ? true : false,
    //     ]]);

    //     if (!$ad) {
    //         return $ads->first();
    //     }

    //     if ($state->last_seen_at) {
    //         if (now()->diffInSeconds($state->last_seen_at) < $ad->ad_interval) {
    //             return $ad;
    //         }
    //     }

    //     return $ads[$currentIndex + 1] ?? $ads->first();
    // }
    protected function resolveSequence($ads, UserAdState $state, ?string $position, ?string $adType)
    {
        if (empty($ads)) {
            return null;
        } else {
            $index = max(0, $state->current_sequence - 1);
            return $ads[($index + 1) % $ads->count()];
        }
    }

    protected function canShowInterstitial(
        UserAdState $state,
        $ads,
        ?string $trigger
    ): bool {

        // Trigger is optional, not mandatory
        if (!$state->skipped_at) {
            return true;
        }

        $lastIndex = max(0, $state->current_sequence - 1);
        $ad = $ads[$lastIndex] ?? null;

        if (!$ad) {
            return true;
        }

        // Only block if skip behavior is deferred AND interval not passed
        if (
            $ad->skip_behaviour === 'deferred_next' &&
            now()->diffInSeconds($state->skipped_at) < $ad->ad_interval
        ) {
            return false;
        }

        return true;
    }


    protected function updateState(UserAdState $state, Ad $ad, int $index): void
    {
        $state->update([
            'current_sequence' => $index + 1,
            'last_seen_at' => now(),
        ]);
        Cache::put(
            $this->stateCacheKey(
                $state->mappable_id,
                $state->ad_type,
                $state->position,
                $state->user_id,
                $state->visitor_id
            ),
            $state->id,
            $this->stateTtl
        );
    }

    protected function persistView(
        Ad $ad,
        string $blogId,
        ?string $userId,
        ?string $visitorId
    ): void {
        $identity = $userId
            ? "user:{$userId}"
            : "visitor:{$visitorId}";

        $lockKey = "ads:view_lock:{$ad->id}:{$identity}";

        if (Cache::has($lockKey)) {
            return;
        }

        Cache::put($lockKey, true, $this->viewLockTtl);

        AdImpression::create([
            'id' => Str::uuid(),
            'ad_id' => $ad->id,
            'mappable_id' => $blogId,
            'mappable_type' => Blog::class,
            'user_id' => $userId,
            'visitor_id' => $visitorId,
            'language' => App::getLocale(),
            'action' => 'view',
        ]);
        $ad->incrementMetric('impressions', 1, App::getLocale());
    }

    protected function formatResponse(Ad $ad): array
    {
        $mapping = $ad->mappings->first();
        Log::debug('[ADS] Formatting ad response', ['data' => [
            'ad_id' => $ad->id,
            'mapping_id' => $mapping->id,
            'skip_behaviour' => $mapping->skip_behavior,
        ]]);
        $this->applyAdTranslations($ad);
        return [
            'id' => $ad->id,
            'type' => $ad->type,
            'position' => $ad->position,
            'title' => $ad->title,
            'description' => $ad->description,
            'media_type' => $ad->media_type,
            'redirect_url' => $ad->redirect_url,
            'cta_label' => $ad->cta_label,
            'media_url' => $this->storage->presignedDownloadUrl($ad->media_url, config('app.aws_temp_url_expires')),
            // mapping-driven
            'sequence' => $mapping->sequence,
            'skip_behaviour' => $mapping->skip_behavior,
            'skip_interval' => $mapping->custom_skip_interval > 0
                ? (int) $mapping->custom_skip_interval
                : (int) $ad->skip_interval,

            // override-aware interval
            'ad_interval' => $mapping->custom_ad_interval > 0
                ? (int) $mapping->custom_ad_interval
                : (int) $ad->ad_interval,
        ];
    }

    protected function stateCacheKey(
        string $blogId,
        string $type,
        ?string $position,
        ?string $userId,
        ?string $visitorId
    ): string {
        $identity = $userId
            ? "user:{$userId}"
            : "visitor:{$visitorId}";

        return "ads:state:blog:{$blogId}:{$type}:" . ($position ?? 'none') . ":{$identity}";
    }

    protected function applyAdTranslations(Ad $ad): void
    {
        if (method_exists($ad, 'applyTranslations')) {
            $ad->applyTranslations();
        }
    }

    public function resolveForForumTopic(
        string $topicId,
        string $adType,
        ?string $userId,
        ?string $visitorId,
        ?string $trigger = null,
        ?string $position = null
    ): ?array {
        Log::debug('[ADS] Resolve for forum topic start', ['data' => compact(
            'topicId',
            'adType',
            'userId',
            'visitorId',
            'trigger'
        )]);
        if (!$userId && !$visitorId) {
            Log::warning('[ADS] No userId or visitorId → abort');
            return null;
        }

        $ads = $this->getMappedAdsForForumTopic($topicId, $adType, $position);

        if ($ads->isEmpty()) {
            return null;
        }

        $state = $this->getUserStateForForumTopic(
            $topicId,
            $adType,
            $position,
            $userId,
            $visitorId
        );

        $resolvedAd = $this->resolveSequence($ads, $state, $position, $adType);

        if (!$resolvedAd) {
            return null;
        }

        $this->persistViewForForumTopic($resolvedAd, $topicId, $userId, $visitorId);

        $index = $ads->search(fn($ad) => $ad->id === $resolvedAd->id);
        $this->updateState($state, $resolvedAd, $index);

        return $this->formatResponse($resolvedAd);
    }

    protected function getMappedAdsForForumTopic(
        string $topicId,
        string $type,
        ?string $position = null
    ) {
        $cacheKey = "ads:mapped:forum_topic:{$topicId}:{$type}:" . ($position ?? 'none');

        return Cache::remember($cacheKey, $this->adsMappingTtl, function () use ($topicId, $type, $position) {
            return Ad::query()
                ->where('type', $type)
                ->where('status', true)
                ->when(
                    $type === 'banner' && $position,
                    fn($q) => $q->where('position', $position)
                )
                ->whereHas('mappings', function ($q) use ($topicId) {
                    $q->where('mappable_id', $topicId)
                        ->where('mappable_type', ForumTopic::class)
                        ->where('is_active', true);
                })
                ->with(['mappings' => function ($q) use ($topicId) {
                    $q->where('mappable_id', $topicId)
                        ->orderBy('sequence');
                }])
                ->get()
                ->sortBy(fn($ad) => $ad->mappings->first()->sequence)
                ->values();
        });
    }

    protected function getUserStateForForumTopic(
        string $topicId,
        string $type,
        ?string $position,
        ?string $userId,
        ?string $visitorId
    ): UserAdState {
        $identity = $userId ? "user:$userId" : "visitor:$visitorId";

        $cacheKey = "ads:state:forum_topic:{$topicId}:{$type}:" . ($position ?? 'none') . ":{$identity}";

        if ($stateId = Cache::get($cacheKey)) {
            if ($state = UserAdState::find($stateId)) {
                return $state;
            }
            Cache::forget($cacheKey);
        }

        $state = UserAdState::firstOrCreate([
            'mappable_id'   => $topicId,
            'mappable_type' => ForumTopic::class,
            'ad_type'       => $type,
            'position'      => $position,
            'user_id'       => $userId,
            'visitor_id'    => $visitorId,
        ], [
            'id' => Str::uuid(),
            'current_sequence' => 1,
        ]);

        Cache::put($cacheKey, $state->id, $this->stateTtl);

        return $state;
    }

    protected function persistViewForForumTopic(
        Ad $ad,
        string $topicId,
        ?string $userId,
        ?string $visitorId
    ): void {
        $identity = $userId ? "user:$userId" : "visitor:$visitorId";
        $lockKey = "ads:view_lock:forum_topic:{$ad->id}:{$identity}";

        if (Cache::has($lockKey)) {
            return;
        }

        Cache::put($lockKey, true, $this->viewLockTtl);

        AdImpression::create([
            'id' => Str::uuid(),
            'ad_id' => $ad->id,
            'mappable_id' => $topicId,
            'mappable_type' => ForumTopic::class,
            'user_id' => $userId,
            'visitor_id' => $visitorId,
            'language' => App::getLocale(),
            'action' => 'view',
        ]);

        $ad->incrementMetric('impressions', 1, App::getLocale());
    }
}
