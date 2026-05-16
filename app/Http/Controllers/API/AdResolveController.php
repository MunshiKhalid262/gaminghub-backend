<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Ads\AdResolverService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use App\Helpers\ApiResponse;
use App\Services\TranslationService;
use App\Models\Ad;
use Illuminate\Support\Str;
use App\Models\AdClick;
use Illuminate\Support\Facades\App;

class AdResolveController extends Controller
{
    public function __construct(
        protected AdResolverService $adResolver,
        protected TranslationService $translationService
    ) {}

    /**
     * Resolve next ad for a blog
     */
    public function resolve(Request $request)
    {
        $data = $request->validate([
            'blog_id' => ['required', 'uuid'],
            'type' => ['required', Rule::in(['banner', 'interstitial'])],
            'trigger' => ['nullable', 'string'],
        ]);

        if ($request->input('type') === 'banner') {
            $request->validate([
                'position' => ['required', 'string', Rule::in(['top', 'bottom', 'middle', 'side'])]
            ]);
        }

        $position = $request->input('position', null);

        $user = auth('sanctum')->user();

        $userId = $user?->id;
        $visitorId = $request->header('X-Visitor-Id');

        // Identity is mandatory
        if (!$userId && !$visitorId) {
            return ApiResponse::error('Missing visitor identity', 422);
        }

        $ad = $this->adResolver->resolveForBlog(
            $data['blog_id'],
            $data['type'],
            $userId,
            $visitorId,
            $data['trigger'] ?? null,
            $position
        );

        return ApiResponse::success([
            'ad' => $ad
        ], $this->translationService->getTranslationForApiResponse('resolve_next_ad_success', 'messages'));
    }

    public function clickOnAd(Request $request, Ad $ad)
    {
        try {
            $request->validate([
                'blog_id' => ['required', 'uuid']
            ]);
            $user = auth('sanctum')->user();
            $userId = $user?->id ?? null;
            $visitorId = $request->header('X-Visitor-Id');

            // Identity is mandatory
            if (!$userId && !$visitorId) {
                return ApiResponse::error('Missing visitor identity', 422);
            }

            // Detect language
            $locale = strtolower(substr(
                $request->header('Accept-Language')
                    ?? $request->header('Language')
                    ?? config('translatable.default_locale', 'en'),
                0,
                2
            ));

            // Log the click
            AdClick::create([
                'id'         => (string) Str::uuid(),
                'ad_id'      => $ad->id,
                'blog_id'    => $request->input('blog_id'),
                'user_id'    => $userId,
                'visitor_id' => $visitorId,
                'language'   => $locale,
                'ip'         => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            // Increment click count
            $ad->incrementMetric('clicks', 1, $locale);

            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('ad_click_logged_success', 'messages'));
        } catch (\Exception $e) {
            Log::error('Error logging ad click: ' . $e->getMessage());
            return ApiResponse::error('Failed to log ad click', 500);
        }
    }

    /**
     * Resolve next banner ad for a topic
     */
    public function resolveNextBannerForTopic(Request $request)
    {
        $data = $request->validate([
            'topic_id' => ['required', 'uuid'],
            'position' => ['required', Rule::in(['top', 'bottom', 'middle', 'side'])],
            'trigger' => ['nullable', 'string'],
        ]);

        $user = auth('sanctum')->user();

        $userId = $user?->id;
        $visitorId = $request->header('X-Visitor-Id');

        // Identity is mandatory
        if (!$userId && !$visitorId) {
            return ApiResponse::error('Missing visitor identity', 422);
        }

        $ad = $this->adResolver->resolveForForumTopic(
            $data['topic_id'],
            'banner',
            $userId,
            $visitorId,
            $data['trigger'] ?? null,
            $data['position']
        );

        return ApiResponse::success([
            'ad' => $ad
        ], $this->translationService->getTranslationForApiResponse(
            'resolve_next_topic_banner_success',
            'messages'
        ));
    }

    public function clickOnForumAd(Request $request, Ad $ad)
    {
        try {
            $request->validate([
                'forum_topic_id' => ['required', 'uuid']
            ]);

            $user = auth('sanctum')->user();
            $userId = $user?->id ?? null;
            $visitorId = $request->header('X-Visitor-Id');

            // Identity is mandatory
            if (!$userId && !$visitorId) {
                return ApiResponse::error('Missing visitor identity', 422);
            }

            // Detect language
            $locale = strtolower(substr(
                $request->header('Accept-Language')
                    ?? $request->header('Language')
                    ?? config('translatable.default_locale', 'en'),
                0,
                2
            ));

            AdClick::create([
                'id'             => (string) Str::uuid(),
                'ad_id'          => $ad->id,
                'forum_topic_id' => $request->input('forum_topic_id'),
                'user_id'        => $userId,
                'visitor_id'     => $visitorId,
                'language'       => $locale,
                'ip'             => $request->ip(),
                'user_agent'     => $request->userAgent(),
                'created_at'     => now(),
            ]);

            // Increment click metric
            $ad->incrementMetric('clicks', 1, $locale);

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse(
                    'ad_click_logged_success',
                    'messages'
                )
            );
        } catch (\Exception $e) {
            Log::error('Error logging forum ad click', [
                'error' => $e->getMessage(),
                'ad_id' => $ad->id ?? null,
            ]);

            return ApiResponse::error('Failed to log ad click', 500);
        }
    }
}
