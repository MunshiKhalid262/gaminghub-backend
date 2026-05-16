<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;
use App\Models\{AdMapping, AdClick, AdImpression, Blog, Ad};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\Storage\S3StorageService;

class AdsReportController extends Controller
{
    public function __construct(
        protected S3StorageService $storage
    ) {}

    /**
     * Get Ads Performance Report for a Blog
     */
    /**
     * Get Ads Performance Report for a Blog
     */
    public function index(Request $request, string $blogId)
    {
        try {
            Blog::where('id', $blogId)->firstOrFail();

            $locale = $request->get('lang', app()->getLocale());

            // Filters
            $fromDate = $request->get('from_date');
            $toDate   = $request->get('to_date');
            $title    = $request->get('title');
            $type     = $request->get('type'); // banner / interstitial

            // Cache key (blog + locale + filters)
            $cacheKey = "blog_ads_report:{$blogId}:{$locale}:" . md5(json_encode([
                $fromDate,
                $toDate,
                $title,
                $type
            ]));

            // Cache TTL (seconds)
            $ttl = 300; // 5 minutes

            return Cache::remember($cacheKey, $ttl, function () use (
                $blogId,
                $locale,
                $fromDate,
                $toDate,
                $title,
                $type
            ) {

                // 1. Fetch mappings with ads + translations (apply ad-level filters)
                $mappings = AdMapping::with(['ad.translations'])
                    ->where('mappable_id', $blogId)
                    ->where('mappable_type', Blog::class)
                    ->whereHas('ad', function ($q) use ($title, $type) {
                        if ($title) {
                            $q->where('title', 'like', "%{$title}%");
                        }

                        if ($type) {
                            $q->where('type', $type);
                        }
                    })
                    ->orderBy('sequence')
                    ->get();

                // 2. Collect ad IDs
                $adIds = $mappings->pluck('ad_id')->unique()->values();

                // 3. Aggregate clicks (blog + locale + date range)
                $clicksMap = AdClick::whereIn('ad_id', $adIds)
                    ->where('blog_id', $blogId)
                    ->where('language', $locale)
                    ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->selectRaw('ad_id, COUNT(*) as clicks')
                    ->groupBy('ad_id')
                    ->pluck('clicks', 'ad_id');

                // 4. Aggregate impressions (blog + locale + date range)
                $impressionsMap = AdImpression::whereIn('ad_id', $adIds)
                    ->where('mappable_id', $blogId)
                    ->where('mappable_type', Blog::class)
                    ->where('language', $locale)
                    ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->selectRaw('ad_id, COUNT(*) as impressions')
                    ->groupBy('ad_id')
                    ->pluck('impressions', 'ad_id');

                // 5. Build response (UNCHANGED)
                $ads = $mappings->map(function ($mapping) use ($locale, $clicksMap, $impressionsMap) {

                    $ad = $mapping->ad;

                    // Apply translations
                    $ad->applyAdTranslations($locale);

                    $clicks = (int) ($clicksMap[$ad->id] ?? 0);
                    $impressions = (int) ($impressionsMap[$ad->id] ?? 0);

                    return [
                        'ad_id'        => $ad->id,
                        'title'        => $ad->title,
                        'description'  => $ad->description,
                        'media_type'   => $ad->media_type,
                        'media_url'    => $ad->media_url
                            ? $this->storage->presignedDownloadUrl(
                                $ad->media_url,
                                config('app.aws_temp_url_expires')
                            )
                            : null,
                        'type'         => $ad->type,
                        'status'       => (bool) $mapping->is_active,
                        'sequence'     => $mapping->sequence,
                        'clicks'       => $clicks,
                        'impressions'  => $impressions,
                        'ctr'          => $impressions > 0
                            ? round(($clicks / $impressions) * 100, 2)
                            : 0.00,
                    ];
                });

                return [
                    'blog_id' => $blogId,
                    'locale'  => $locale,
                    'ads'     => $ads,
                ];
            });
        } catch (\Throwable $e) {

            Log::error('Blog Ad Performance Error', [
                'blog_id' => $blogId,
                'error'   => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to fetch ad performance', 500);
        }
    }

    /**
     * Compare Single Ad Performance Across Languages for a Blog
     */
    public function compareAdByLanguages(Request $request)
    {
        try {
            $blogId    = $request->input('blog_id');
            $adId      = $request->input('ad_id');
            $languages = $request->input('languages', []);
            $fromDate  = $request->input('from_date');
            $toDate    = $request->input('to_date');

            Blog::where('id', $blogId)->firstOrFail();
            Ad::where('id', $adId)->firstOrFail();

            // Cache key (blog + ad + languages + date range)
            $cacheKey = 'ad_language_comparison:' . md5(json_encode([
                'blog_id'   => $blogId,
                'ad_id'     => $adId,
                'languages' => $languages,
                'from'      => $fromDate,
                'to'        => $toDate,
            ]));

            // Cache TTL
            $ttl = 300; // 5 minutes

            return Cache::remember($cacheKey, $ttl, function () use (
                $blogId,
                $adId,
                $languages,
                $fromDate,
                $toDate
            ) {

                $comparison = [];

                foreach ($languages as $locale) {

                    // Clicks per language (optional date range)
                    $clicks = AdClick::where('ad_id', $adId)
                        ->where('blog_id', $blogId)
                        ->where('language', $locale)
                        ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                        ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                        ->count();

                    // Impressions per language (optional date range)
                    $impressions = AdImpression::where('ad_id', $adId)
                        ->where('mappable_id', $blogId)
                        ->where('mappable_type', Blog::class)
                        ->where('language', $locale)
                        ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                        ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                        ->count();

                    $comparison[$locale] = [
                        'language'     => $locale,
                        'clicks'       => $clicks,
                        'impressions'  => $impressions,
                        'ctr'          => $impressions > 0
                            ? round(($clicks / $impressions) * 100, 2)
                            : 0.00,
                    ];
                }

                return [
                    'blog_id'    => $blogId,
                    'ad_id'      => $adId,
                    'comparison' => $comparison,
                ];
            });
        } catch (\Throwable $e) {

            Log::error('Ad Language Comparison Error', [
                'blog_id' => $request->get('blog_id'),
                'ad_id'   => $request->get('ad_id'),
                'error'   => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to compare ad by languages', 500);
        }
    }
}
