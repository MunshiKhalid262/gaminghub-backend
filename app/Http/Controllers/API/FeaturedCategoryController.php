<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\FeaturedCategory;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Log;

class FeaturedCategoryController extends Controller
{
    public function index()
    {
        try {
            $categories = FeaturedCategory::query()
                ->with('translations')
                ->orderBy('name')
                ->get(['id', 'name', 'slug']);
            $categories->each->applyTranslations();
            return ApiResponse::success($categories, 'Featured categories fetched successfully.');
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Fetch featured categories failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }
}
