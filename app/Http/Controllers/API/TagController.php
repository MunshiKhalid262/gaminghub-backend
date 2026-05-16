<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Models\Tag;
use App\Services\TranslationService;
use Illuminate\Support\Facades\Log;

class TagController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }
    // Fetch all available tags for registration or preferences
    public function index()
    {
        try {
            Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching available tags...");
            $tags = Tag::whereHas('games')->orWhereHas('tournaments')->get(['id', 'name']);
            return ApiResponse::success($tags, $this->translationService->getTranslationForApiResponse('tag_list_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch tags.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tag_list_failed', 'messages'), 500);
        }
    }
}
