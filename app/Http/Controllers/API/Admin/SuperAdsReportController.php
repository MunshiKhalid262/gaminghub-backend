<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\SuperAdClick;
use App\Models\SuperAdImpression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SuperAdsReportController extends Controller
{
    /**
     * Get Super Ads Performance Report
     */

    public function index(Request $request)
    {
        try {

            $locale = $request->get('lang', App::getLocale());

            $fromDate = $request->get('from_date');
            $toDate = $request->get('to_date');
            $title = $request->get('title');
            $type = $request->get('type');

            $cacheKey = "super_ads_report_" . md5(json_encode([
                'lang' => $locale,
                'from' => $fromDate,
                'to' => $toDate,
                'title' => $title,
                'type' => $type
            ]));

            $data = Cache::remember($cacheKey, now()->addMinutes(10), function () use ($locale, $fromDate, $toDate, $title, $type) {

                $ads = Ad::query()
                    ->where('is_super_ad', true)
                    ->when($title, fn($q) => $q->where('title', 'like', "%{$title}%"))
                    ->when($type, fn($q) => $q->where('type', $type))
                    ->get();

                $adIds = $ads->pluck('id');

                $clicksMap = SuperAdClick::whereIn('ad_id', $adIds)
                    ->where('language', $locale)
                    ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->selectRaw('ad_id, COUNT(*) as clicks')
                    ->groupBy('ad_id')
                    ->pluck('clicks', 'ad_id');

                $impressionsMap = SuperAdImpression::whereIn('ad_id', $adIds)
                    ->where('language', $locale)
                    ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                    ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                    ->selectRaw('ad_id, COUNT(*) as impressions')
                    ->groupBy('ad_id')
                    ->pluck('impressions', 'ad_id');

                return $ads->map(function ($ad) use ($clicksMap, $impressionsMap) {

                    $clicks = (int) ($clicksMap[$ad->id] ?? 0);
                    $impressions = (int) ($impressionsMap[$ad->id] ?? 0);

                    return [
                        'ad_id' => $ad->id,
                        'title' => $ad->title,
                        'type' => $ad->type,
                        'clicks' => $clicks,
                        'impressions' => $impressions,
                        'ctr' => $impressions > 0
                            ? round(($clicks / $impressions) * 100, 2)
                            : 0.00
                    ];
                });
            });

            return ApiResponse::success($data, 'Super ads report fetched successfully.');
        } catch (\Throwable $e) {

            Log::error('Super Ads Report Error', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to fetch super ads report', 500);
        }
    }

    /**
     * Compare Super Ad Performance Across Languages
     */
    public function compareSuperAdByLanguages(Request $request)
    {
        try {

            $adId      = $request->input('ad_id');
            $languages = $request->input('languages', []);
            $fromDate  = $request->input('from_date');
            $toDate    = $request->input('to_date');

            Ad::where('id', $adId)
                ->where('is_super_ad', true)
                ->firstOrFail();

            // Cache key
            $cacheKey = 'super_ad_language_comparison:' . md5(json_encode([
                'ad_id'     => $adId,
                'languages' => $languages,
                'from'      => $fromDate,
                'to'        => $toDate,
            ]));

            $ttl = 300; // 5 minutes

            return Cache::remember($cacheKey, $ttl, function () use (
                $adId,
                $languages,
                $fromDate,
                $toDate
            ) {

                $comparison = [];

                foreach ($languages as $locale) {

                    // Clicks per language
                    $clicks = SuperAdClick::where('ad_id', $adId)
                        ->where('language', $locale)
                        ->when($fromDate, fn($q) => $q->whereDate('created_at', '>=', $fromDate))
                        ->when($toDate, fn($q) => $q->whereDate('created_at', '<=', $toDate))
                        ->count();

                    // Impressions per language
                    $impressions = SuperAdImpression::where('ad_id', $adId)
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
                    'ad_id'      => $adId,
                    'comparison' => $comparison,
                ];
            });
        } catch (\Throwable $e) {

            Log::error('Super Ad Language Comparison Error', [
                'ad_id' => $request->get('ad_id'),
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to compare super ad by languages', 500);
        }
    }
}
