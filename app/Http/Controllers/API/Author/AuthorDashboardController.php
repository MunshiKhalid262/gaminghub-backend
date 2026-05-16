<?php

namespace App\Http\Controllers\API\Author;

use App\Constants\Role;
use App\Http\Controllers\Controller;
use App\Models\Blog;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;
use App\Models\AuthorRequest;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;

class AuthorDashboardController extends Controller
{
    protected $storage;
    public function __construct(S3StorageService $storage)
    {
        $this->storage = $storage;
    }
    /**
     * Dashboard Summary API
     */
    public function index(Request $request)
    {
        try {

            $user = $request->user('sanctum');

            $blogsQuery = Blog::visibleTo($user)
                ->where('is_published', true)
                ->where('status', 'published');

            // Summary Stats
            $summary = (clone $blogsQuery)
                ->selectRaw('
                    COUNT(*) as total_articles,
                    SUM(COALESCE(list_view,0) + COALESCE(detail_view,0)) as total_views
                ')
                ->first();

            $totalArticles = $summary->total_articles ?? 0;
            $totalViews = $summary->total_views ?? 0;

            $averageViewsPerArticle = $totalArticles > 0
                ? round($totalViews / $totalArticles, 2)
                : 0;

            // Monthly Views
            $monthlyViews = (clone $blogsQuery)
                ->selectRaw("DATE_FORMAT(published_at,'%Y-%m') as month")
                ->selectRaw('SUM(COALESCE(list_view,0) + COALESCE(detail_view,0)) as views')
                ->whereNotNull('published_at')
                ->groupBy('month')
                ->orderBy('month')
                ->get();

            return ApiResponse::success([
                'summary' => [
                    'total_articles' => $totalArticles,
                    'total_views' => (int)$totalViews,
                    'average_views_per_article' => (float)$averageViewsPerArticle,
                ],
                'monthly_views' => $monthlyViews,
            ]);
        } catch (\Exception $e) {

            Log::error('Author dashboard error', [
                'user_id' => $request->user('sanctum')?->id,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to fetch dashboard data', 500, $e->getMessage());
        }
    }


    /**
     * Paginated Top Articles API
     */
    public function topArticles(Request $request)
    {
        try {

            $user = $request->user('sanctum');

            $blogsQuery = Blog::visibleTo($user)
                ->where('is_published', true)
                ->where('status', 'published');

            $topArticles = (clone $blogsQuery)
                ->select('id', 'title')
                ->selectRaw('(COALESCE(list_view,0) + COALESCE(detail_view,0)) as views')
                ->orderByDesc('views')
                ->take(50)
                ->paginate(5);

            return ApiResponse::success($topArticles);
        } catch (\Exception $e) {

            Log::error('Author top articles error', [
                'user_id' => $request->user('sanctum')?->id,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to fetch top articles', 500, $e->getMessage());
        }
    }

    /**
     * Author Profile Summary API
     */
    public function authorProfileSummary(Request $request)
    {
        try {
            $can_apply_for_author = null;
            $already_author = null;
            $authUser = $request->user('sanctum');
            $userId = $request->query('user_id') ?? $authUser?->id;

            if (!$userId) {
                return ApiResponse::error('User ID is required', 400);
            }

            if ($authUser) {
                $authUser->loadMissing('roles');
                $can_apply_for_author = true;
                $already_author = false;
                // Already Author
                if ($authUser->hasRole(Role::AUTHOR)) {
                    $can_apply_for_author = false;
                    $already_author = true;
                }
                $existingRequest = AuthorRequest::where('user_id', $authUser->id)
                    ->where('status', 'pending')
                    ->exists();

                if ($existingRequest) {
                    $can_apply_for_author = false;
                }
            }

            $blogsQuery = Blog::with(['translations', 'images'])
                ->where('created_by', $userId)
                ->where('is_published', true);

            // Summary
            $summary = (clone $blogsQuery)
                ->selectRaw('
                COUNT(*) as total_articles,
                SUM(COALESCE(list_view,0) + COALESCE(detail_view,0)) as total_views
            ')
                ->first();

            // Paginated Articles
            $articles = (clone $blogsQuery)
                ->select('id', 'title', 'slug', 'summary', 'published_at', 'list_view', 'detail_view')
                ->selectRaw('(COALESCE(list_view,0) + COALESCE(detail_view,0)) as views')
                ->orderByDesc('published_at')
                ->paginate(10);

            $articles->getCollection()->transform(function ($item) {

                foreach ($item->images as $image) {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                }

                $this->applyBlogTranslations($item);
                $item->makeHidden('translations');

                return $item;
            });

            return ApiResponse::success([
                'author_id' => $userId,
                'can_apply_for_author' => $can_apply_for_author,
                'already_author' => $already_author,
                'summary' => [
                    'total_articles' => $summary->total_articles ?? 0,
                    'total_views' => $summary->total_views ?? 0,
                ],
                'articles' => $articles,
            ]);
        } catch (\Exception $e) {

            Log::error('Author profile error', [
                'user_id' => $userId,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                'Failed to fetch author profile',
                500,
                $e->getMessage()
            );
        }
    }

    private function applyBlogTranslations($blog)
    {
        $blog->applyTranslations();
    }
}
