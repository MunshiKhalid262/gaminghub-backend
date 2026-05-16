<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Services\BlogTranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Helpers\ApiResponse;
use Exception;

class BlogTranslationController extends Controller
{
    protected $translationService;

    public function __construct(BlogTranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    /**
     * 1. Bulk translation API
     */
    public function bulkTranslate(Request $request)
    {
        try {
            $request->validate([
                'blog_ids' => 'required|array',
                'blog_ids.*' => 'uuid|exists:blogs,id',
                'locale' => 'required|string|size:2',
                'fields' => 'sometimes|array'
            ]);

            $blogs = $this->translationService->bulkTranslate(
                $request->blog_ids,
                $request->locale,
                $request->fields ?? []
            );

            return ApiResponse::success(
                $blogs,
                'Blogs translated successfully.'
            );
        } catch (Exception $e) {
            Log::error("Bulk Translate Error: " . $e->getMessage());
            return ApiResponse::error("Something went wrong", 500);
        }
    }

    /**
     * 2. Single blog translation
     */
    public function translate(Request $request, $blogId)
    {
        try {
            $request->validate([
                'locale' => 'required|string|size:2',
                'fields' => 'sometimes|array'
            ]);

            $blog = Blog::findOrFail($blogId);

            $this->translationService->translateBlog(
                $blog,
                $request->locale,
                $request->fields ?? []
            );

            return ApiResponse::success(
                $blog->fresh(),
                "Blog translated successfully."
            );
        } catch (Exception $e) {
            Log::error("Single Blog Translation Error: " . $e->getMessage());
            return ApiResponse::error("Something went wrong", 500);
        }
    }
}
