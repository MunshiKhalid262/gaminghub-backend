<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{Blog, BlogCategory, BlogImage};
use App\Helpers\{ApiResponse, TranslationHelper, DbHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\Storage\S3StorageService;
use App\Services\Ads\AdResolverService;
use Illuminate\Support\Str;
use App\Services\{TagService, TranslationService, RecommendationService, BlogRecommendationService};
use Illuminate\Support\Facades\Log;
use App\Constants\Role;

class BlogController extends Controller
{
    protected TagService $tagService;
    protected TranslationService $translationService;
    protected S3StorageService $storage;
    protected RecommendationService $recommendationService;
    protected BlogRecommendationService $blogRecommendationService;
    protected AdResolverService $adResolver;

    public function __construct(TagService $tagService, TranslationService $translationService, S3StorageService $storage, RecommendationService $recommendationService, BlogRecommendationService $blogRecommendationService, AdResolverService $adResolver)
    {
        $this->tagService = $tagService;
        $this->translationService = $translationService;
        $this->storage = $storage;
        $this->recommendationService = $recommendationService;
        $this->blogRecommendationService = $blogRecommendationService;
        $this->adResolver = $adResolver;
    }

    public function index(Request $request)
    {
        try {
            // -----------------------------
            // Validate request parameters
            // -----------------------------
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'tag_id' => 'sometimes|uuid|exists:tags,id',
                'category_slug' => 'sometimes|string|exists:blog_categories,slug',
                'all' => 'sometimes|boolean',
            ]);

            // get locale from request header
            $locale    = $this->getRequestLocale($request);

            // -------------------------
            // Base Query
            // -------------------------
            $query = Blog::with([
                'translations',
                'tags',
                'images',
                'creator:id,name,avatar',
            ])->where('status', 'published')->whereJsonContains('publish_languages', $locale);


            // -------------------------
            // Logged-in user (optional)
            // -------------------------
            $user = auth('sanctum')->user() ?? null;
            if ($user) {
                // Optimization: Load roles and tags in one query to avoid N+1 issues
                $user->loadMissing(['roles', 'tags']);
            }

            // Fetch user’s tag names for recommendations
            $userTagNames = collect();
            if ($user && $user->hasRole(Role::USER)) {
                $userTagNames = $user->tags()->pluck('name');
            }

            // -------------------------
            // Apply Filters
            // -------------------------
            $this->applyBlogFilters($query, $request);

            if ($request->boolean('all')) {
                $blogs = $query->get();
            } else {
                $perPage = (int)$request->get('per_page', 20);
                $page = (int)$request->get('page', 1);

                // =====================================
                // HYBRID RECOMMENDATION LOGIC FOR BLOGS
                // =====================================
                $recommended = collect();
                $fallback = collect();

                if ($userTagNames->isNotEmpty()) {

                    // Clone query for recommendation engine
                    $recommendationQuery = clone $query;
                    $this->recommendationService->apply($recommendationQuery, 'blogs', $userTagNames->all());

                    // Paginated recommendation fetch
                    $recommended = $recommendationQuery
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    // Need to fill remaining slots?
                    $remainingSlots = $perPage - $recommended->count();

                    if ($remainingSlots > 0) {
                        $fallback = (clone $query)
                            ->whereNotIn('id', $recommended->pluck('id'))
                            ->orderByDesc('created_at')
                            ->skip(($page - 1) * $perPage)
                            ->take($remainingSlots)
                            ->get();
                    }
                } else {
                    // No logged-in user OR no tags → fallback to latest blogs
                    $query->orderByDesc('created_at');
                    $fallback = (clone $query)
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();
                }

                // Merge recommended + fallback
                $merged = $recommended->merge($fallback);

                // Maintain Pagination format
                $total = $query->count();

                $blogs = new \Illuminate\Pagination\LengthAwarePaginator(
                    $merged,
                    $total,
                    $perPage,
                    $page,
                    ['path' => url($request->path()), 'query' => $request->query()]
                );
            }

            // -------------------------------------------
            // Final Response Transformation per Blog item
            // -------------------------------------------
            $collection = $blogs instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $blogs->getCollection()
                : $blogs;

            $collection->each(function ($blog) use ($user) {

                // Log view by user
                if ($user && $user->hasRole(Role::USER)) {
                    DbHelper::logAndIncrement($blog, 'list_view', $user->id);
                    $blog->refresh();
                }

                // Convert image_path → presigned url
                foreach ($blog->images as $image) {
                    $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
                }

                // creator avatar presigned url
                if ($blog->creator && $blog->creator->avatar) {
                    $blog->creator->avatar_url = $this->storage->presignedDownloadUrl($blog->creator->avatar, config('app.aws_temp_url_expires'));
                }

                // Apply translations (title, content, summary resolved by locale)
                $this->applyBlogTranslations($blog);
                $blog->makeHidden('translations');
            });

            return ApiResponse::success(
                $blogs,
                $this->translationService->getTranslationForApiResponse('blogs_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error('Blog List Error: ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }
    public function getRequestLocale(Request $request): string
    {
        $header = $request->header('Accept-Language');

        if (!$header) return 'en';

        $short = strtolower(substr($header, 0, 2));

        return in_array($short, ["en", "zh", "de", "fr", "es", "it", "ro"]) ? $short : 'en';
    }

    private function applyBlogFilters($query, Request $request)
    {
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%$search%")
                    ->orWhere('content', 'like', "%$search%");
            });
        }

        if ($request->filled('tag_id')) {
            $tagId = $request->tag_id;
            $query->whereHas('tags', function ($q) use ($tagId) {
                $q->where('tags.id', $tagId);
            });
        }

        if ($request->filled('category_slug')) {
            $query->whereHas(
                'category',
                fn($q) =>
                $q->where('slug', $request->input('category_slug'))
            );
        }
    }

    private function applyBlogTranslations($blog)
    {
        $blog->applyTranslations();
    }

    public function show($slug, Request $request)
    {
        $visitorId = $request->header('X-Visitor-Id') ?? null;
        $user = auth('sanctum')->user() ?? null;
        if ($user) {
            $user->loadMissing('roles');
        }
        $blog = Blog::with(['translations', 'images', 'tags', 'creator:id,name,avatar',])->where('slug', $slug)->first();
        $userId = $user?->id;
        // Increment the detail_view column once per user
        if ($user && $user->hasRole(Role::USER)) {
            DbHelper::logAndIncrement($blog, 'detail_view', $userId);
            $blog->refresh();
        }
        $blog->applyTranslations();
        foreach ($blog->images as $image) {
            try {
                $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
            } catch (\Throwable $e) {
                $image->image_url = null;
            }
        }

        // creator avatar presigned url
        if ($blog->creator && $blog->creator->avatar) {
            $blog->creator->avatar_url = $this->storage->presignedDownloadUrl($blog->creator->avatar, config('app.aws_temp_url_expires'));
        }


        $ads = [
            'banners' => [
                'top' => $this->adResolver->resolveForBlog(
                    $blog->id,
                    'banner',
                    $userId,
                    $visitorId,
                    'page_load',
                    'top'
                ),
                'middle' => $this->adResolver->resolveForBlog(
                    $blog->id,
                    'banner',
                    $userId,
                    $visitorId,
                    'page_load',
                    'middle'
                ),
                'bottom' => $this->adResolver->resolveForBlog(
                    $blog->id,
                    'banner',
                    $userId,
                    $visitorId,
                    'page_load',
                    'bottom'
                ),
                'side' => $this->adResolver->resolveForBlog(
                    $blog->id,
                    'banner',
                    $userId,
                    $visitorId,
                    'page_load',
                    'side'
                ),
            ],
            'interstitial' => $this->adResolver->resolveForBlog(
                $blog->id,
                'interstitial',
                $userId,
                $visitorId,
                'page_load'
            ),
        ];

        $data = [
            'blog' => $blog,
            'ads' => $ads,
        ];


        return ApiResponse::success($data, $this->translationService->getTranslationForApiResponse('blog_details_fetched', 'messages'));
    }

    public function relatedBlogs(Request $request, $id)
    {
        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
            ]);

            $perPage = (int) $request->get('per_page', 5);
            $page = (int) $request->get('page', 1);

            $blog = Blog::with(['tags', 'translations', 'creator:id,name,avatar'])->findOrFail($id);

            $related = $this->blogRecommendationService
                ->getPaginatedRelatedBlogs($blog, $perPage, $page);

            $collection = $related->getCollection();

            // Apply translations + image URLs
            $collection->each(function ($item) {
                $item->applyTranslations();

                foreach ($item->images as $image) {
                    $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
                }

                // creator avatar presigned url
                if ($item->creator && $item->creator->avatar) {
                    $item->creator->avatar_url = $this->storage->presignedDownloadUrl($item->creator->avatar, config('app.aws_temp_url_expires'));
                }
            });

            return ApiResponse::success(
                $related,
                $this->translationService->getTranslationForApiResponse('related_blogs_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error("Related Blogs API Error: " . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * Fetch featured blogs for homepage or featured section
     */
    public function featuredList(Request $request)
    {
        Log::info('Fetching featured blog list started');

        try {

            $blogs = Blog::with(['images', 'tags'])
                ->where('status', 'published')
                ->where('is_published', true)
                ->where('is_featured', true)
                ->orderByDesc('featured_at')
                ->paginate(10);

            foreach ($blogs as $blog) {
                foreach ($blog->images as $image) {
                    try {
                        $image->image_url = $this->storage->presignedDownloadUrl(
                            $image->image_path,
                            config('app.aws_temp_url_expires')
                        );
                    } catch (\Throwable $e) {
                        $image->image_url = null;
                    }
                }
            }

            Log::info('Fetching featured blog list completed');

            return ApiResponse::success(
                $blogs,
                $this->translationService->getTranslationForApiResponse('featured_blog_list', 'messages')
            );
        } catch (\Exception $e) {
            Log::error('Featured Blog List Error: ' . $e->getMessage());

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function categories(Request $request)
    {
        $request->validate([
            'per_page'  => 'sometimes|integer|min:1|max:100',
            'search'    => 'sometimes|string|max:255',
            'is_active' => 'sometimes|boolean',
        ]);

        $categories = BlogCategory::withCount('blogs')
            ->when($request->search,    fn($q) => $q->where('name', 'LIKE', "%{$request->search}%"))
            ->when(
                $request->has('is_active'),
                fn($q) => $q->where('is_active', $request->boolean('is_active'))
            )
            ->orderBy('name')
            ->paginate($request->per_page ?? 20);

        return ApiResponse::success(
            $categories,
            $this->translationService->getTranslationForApiResponse('categories_fetched', 'messages')
        );
    }
}
