<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\BlogCategory;
use App\Helpers\ApiResponse;
use App\Services\TranslationService;
use Illuminate\Http\Request;

class BlogCategoryController extends Controller
{
    public function __construct(protected TranslationService $translationService) {}

    public function index(Request $request)
    {
        $request->validate([
            'per_page'  => 'sometimes|integer|min:1|max:100',
            'search'    => 'sometimes|string|max:255',
            'is_active' => 'sometimes|boolean',
            'slug'      => 'sometimes|string|exists:blog_categories,slug',
        ]);

        $categories = BlogCategory::with(['translations'])
            ->withCount('blogs')
            ->when($request->search,    fn($q) => $q->where('name', 'LIKE', "%{$request->search}%"))
            ->when(
                $request->has('is_active'),
                fn($q) => $q->where('is_active', $request->boolean('is_active'))
            )
            ->when($request->slug, function ($q) use ($request) {
                $q->where('slug', $request->slug);
            })
            ->orderBy('name')
            ->get()->each->applyTranslations();


        return ApiResponse::success(
            $categories,
            $this->translationService->getTranslationForApiResponse('categories_fetched', 'messages')
        );
    }
}
