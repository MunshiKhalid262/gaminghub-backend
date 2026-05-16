<?php

namespace App\Http\Controllers\API\Podcast;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Podcast;
use App\Services\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PodcastCreatorDashboardController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    /**
     * GET  /podcast-creator/dashboard
     * Summary dashboard for the authenticated podcast creator.
     */
    public function index(Request $request)
    {
        try {
            $userId = $request->user()->id;

            // ── Podcast status counts ─────────────────────────────────────
            $statusCounts = Podcast::byCreator($userId)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $totalSubmitted = $statusCounts->sum();
            $totalPending   = $statusCounts->get(Podcast::STATUS_PENDING, 0);
            $totalApproved  = $statusCounts->get(Podcast::STATUS_APPROVED, 0);
            $totalRejected  = $statusCounts->get(Podcast::STATUS_REJECTED, 0);

            // ── Engagement totals across all their podcasts ───────────────
            $podcastIds = Podcast::byCreator($userId)->pluck('id');

            $totalLikes = \App\Models\PodcastLike::whereIn('podcast_id', $podcastIds)->count();
            $totalComments = \App\Models\PodcastComment::whereIn('podcast_id', $podcastIds)->count();

            // ── Recent submissions (last 5) ───────────────────────────────
            $recentPodcasts = Podcast::byCreator($userId)
                ->with('categories:id,name,slug')
                ->withCount(['likes', 'comments'])
                ->latest()
                ->limit(5)
                ->get(['id', 'title', 'status', 'is_active', 'is_featured', 'type', 'thumbnail_url', 'created_at']);

            // ── Recently rejected — needs creator attention ───────────────
            $rejectedPodcasts = Podcast::byCreator($userId)
                ->where('status', Podcast::STATUS_REJECTED)
                ->with([
                    'categories:id,name,slug',
                    'approvalLogs' => fn($q) => $q->latest('reviewed_at')->limit(1),
                    'approvalLogs.reviewer:id,name',
                ])
                ->withCount(['likes', 'comments'])
                ->latest()
                ->limit(5)
                ->get(['id', 'title', 'status', 'type', 'thumbnail_url', 'created_at']);

            // ── Build response ────────────────────────────────────────────
            $data = [
                'summary' => [
                    'total_submitted' => $totalSubmitted,
                    'total_pending'   => $totalPending,
                    'total_approved'  => $totalApproved,
                    'total_rejected'  => $totalRejected,
                    'total_likes'     => $totalLikes,
                    'total_comments'  => $totalComments,
                ],
                'recent_podcasts'   => $recentPodcasts,
                'rejected_podcasts' => $rejectedPodcasts,
            ];

            return ApiResponse::success(
                $data,
                $this->translationService->getTranslationForApiResponse('dashboard_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
