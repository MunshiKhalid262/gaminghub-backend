<?php

namespace App\Http\Controllers\API;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AwardWinnerHistory;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AwardWinnerHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        try {
            $histories = AwardWinnerHistory::query()
                ->with([
                    'category.translations',
                    'nominee.reference',
                ])
                ->whereNull('removed_at')
                ->latest('declared_at')
                ->paginate($request->get('per_page', 15));

            // 🔥 Transform response
            $histories->getCollection()->transform(function ($history) {

                $category = $history->category;
                $nominee = $history->nominee;

                // ✅ Apply translations on category
                if ($category && method_exists($category, 'applyTranslations')) {
                    $category->applyTranslations();
                }

                // ✅ Get nominee display data (already handles translations internally)
                $displayData = $nominee?->display_data ?? null;

                return [
                    'id' => $history->id,

                    'category' => $category ? [
                        'id' => $category->id,
                        'name' => $category->name,
                        'module_type' => $category->module_type,
                    ] : null,

                    'nominee' => $nominee ? [
                        'id' => $nominee->id,
                        'vote_count' => $nominee->vote_count,
                        'display_data' => $displayData,
                    ] : null,

                    'declared_at' => $history->declared_at,
                ];
            });

            return ApiResponse::success(
                $histories,
                'Past winners fetched successfully.'
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to fetch past winners.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }
}
