<?php

namespace App\Http\Controllers\API;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\SuperAdClick;
use App\Models\SuperAdImpression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SuperAdAnalyticsController extends Controller
{
    public function clickOnSuperAd(Request $request, Ad $ad)
    {
        try {

            $request->validate([
                'context_type' => ['nullable', 'string'],
                'context_id'   => ['nullable', 'uuid']
            ]);

            $user = auth('sanctum')->user();
            $userId = $user?->id ?? null;
            $visitorId = $request->header('X-Visitor-Id');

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

            SuperAdClick::create([
                'id' => (string) Str::uuid(),
                'ad_id' => $ad->id,
                'user_id' => $userId,
                'visitor_id' => $visitorId,
                'language' => $locale,
                'context_type' => $request->context_type,
                'context_id' => $request->context_id,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return ApiResponse::success([], 'Super ad click logged successfully.');
        } catch (\Throwable $e) {

            Log::error('Super Ad Click Error', [
                'ad_id' => $ad->id,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to log super ad click', 500);
        }
    }

    public function logImpression(Request $request, Ad $ad)
    {
        try {

            $user = auth('sanctum')->user();
            $userId = $user?->id ?? null;
            $visitorId = $request->header('X-Visitor-Id');

            if (!$userId && !$visitorId) {
                return ApiResponse::error('Missing visitor identity', 422);
            }

            $locale = strtolower(substr(
                $request->header('Accept-Language')
                    ?? $request->header('Language')
                    ?? config('translatable.default_locale', 'en'),
                0,
                2
            ));

            SuperAdImpression::create([
                'id' => (string) Str::uuid(),
                'ad_id' => $ad->id,
                'user_id' => $userId,
                'visitor_id' => $visitorId,
                'language' => $locale,
                'context_type' => $request->context_type,
                'context_id' => $request->context_id,
                'device_type' => $request->device_type
            ]);

            return ApiResponse::success([], 'Super ad impression logged.');
        } catch (\Throwable $e) {

            Log::error('Super Ad Impression Error', [
                'ad_id' => $ad->id,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to log impression', 500);
        }
    }
}
