<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Ad;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;

class SuperAdController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;

    public function __construct(S3StorageService $storage, TranslationService $translationService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
    }

    /* ============================================================
        List Super Ads
    ============================================================ */
    public function index(Request $request)
    {
        try {

            $ads = Ad::query()
                ->select([
                    'id',
                    'title',
                    'type',
                    'media_url',
                    'media_type',
                    'redirect_url',
                    'super_ad_order',
                    'ad_interval'
                ])
                ->where('is_super_ad', true)
                ->where('status', true)
                ->when(
                    $request->type,
                    fn($q) => $q->where('type', $request->type)
                )
                ->orderBy('super_ad_order')
                ->get();

            $ads->transform(function ($ad) {
                // Apply translations
                $this->applyAdTranslations($ad);

                $ad->media_url = $this->storage->presignedDownloadUrl(
                    $ad->media_url,
                    config('app.aws_temp_url_expires')
                );
                return $ad;
            });

            return ApiResponse::success($ads, 'Super ads retrieved successfully.');
        } catch (\Throwable $e) {

            Log::error('Super Ads Fetch Error', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to retrieve super ads', 500);
        }
    }

    private function applyAdTranslations($ad)
    {
        $ad->applyAdTranslations();
    }
}
