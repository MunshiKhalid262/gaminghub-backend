<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Helpers\{ApiResponse};
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\LeaderboardService;

class LeaderboardController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected LeaderboardService $leaderboardService;

    public function __construct(S3StorageService $storage, TranslationService $translationService, LeaderboardService $leaderboardService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->leaderboardService = $leaderboardService;
    }
    /**
     * Fetch leaderboard data
     */
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch leaderboard process started...");

        try {
            // ✅ Validate incoming query parameters
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
            ]);

            $leaderboardType = $request->query('type', 'overall');
            $country = $request->query('country');
            $limit = min((int) $request->query('limit', 50), 500); // safety cap
            $now = now('UTC');
            $today = $now->toDateString();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Building leaderboard base query...");

            // ✅ Base subquery for latest leaderboard entry per user
            $latestBase = DB::table('leaderboard as lb1')
                ->select('lb1.user_id', 'lb1.last_earned_points', 'lb1.last_points_type', 'lb1.last_activity_time')
                ->whereRaw('lb1.last_activity_time = (
                SELECT MAX(lb2.last_activity_time)
                FROM leaderboard lb2
                WHERE lb2.user_id = lb1.user_id
            )');

            // Clone base to apply date filters safely
            $latestQuery = clone $latestBase;

            if ($leaderboardType === 'daily') {
                $latestQuery->whereDate('lb1.leaderboard_date', $today);
            } elseif ($leaderboardType === 'weekly') {
                $startOfWeek = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                $endOfWeek = $now->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();
                $latestQuery->whereBetween('lb1.leaderboard_date', [$startOfWeek, $endOfWeek]);
            }

            // ✅ Main leaderboard query
            $query = DB::table('leaderboard')
                ->join('users', 'leaderboard.user_id', '=', 'users.id')
                ->joinSub($latestQuery, 'latest', 'leaderboard.user_id', '=', 'latest.user_id')
                ->select(
                    'leaderboard.user_id',
                    'users.name',
                    'users.country',
                    'users.avatar',
                    DB::raw('SUM(leaderboard.total_points) as total_points'),
                    'latest.last_earned_points',
                    'latest.last_points_type',
                    'latest.last_activity_time'
                );

            if (!empty($country)) {
                $query->where('users.country', $country);
            }

            if ($leaderboardType === 'daily') {
                $query->whereDate('leaderboard.leaderboard_date', $today);
            } elseif ($leaderboardType === 'weekly') {
                $startOfWeek = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                $endOfWeek = $now->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();
                $query->whereBetween('leaderboard.leaderboard_date', [$startOfWeek, $endOfWeek]);
            }

            $query->groupBy(
                'leaderboard.user_id',
                'users.name',
                'users.avatar',
                'users.country',
                'latest.last_earned_points',
                'latest.last_points_type',
                'latest.last_activity_time'
            )
                ->orderByDesc('total_points')
                ->orderByDesc('latest.last_activity_time'); // fallback order

            Log::info(__METHOD__ . "(" . __LINE__ . "): Executing leaderboard query...");

            // ✅ Fetch results
            $leaderboard = $request->boolean('all')
                ? $query->limit($limit)->get()
                : $query->paginate($request->get('per_page', 10));

            // 🏆 Add manual ranking + avatar URL
            $rank = 1;
            foreach ($leaderboard instanceof \Illuminate\Pagination\AbstractPaginator ? $leaderboard->items() : $leaderboard as $entry) {
                $entry->rank = $rank++;
                $entry->avatar_url = !empty($entry->avatar)
                    ? $this->storage->presignedDownloadUrl($entry->avatar, config('app.aws_temp_url_expires'))
                    : null;
                unset($entry->avatar);
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Leaderboard fetched successfully.");

            return ApiResponse::success([
                'leaderboard_type' => $leaderboardType,
                'country' => $country,
                'data' => $leaderboard
            ], $this->translationService->getTranslationForApiResponse('leaderboard_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Leaderboard fetch failed.", [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_fetch_leaderboard', 'messages'), 500);
        }
    }

    public function leaderboard(Request $request)
    {
        $seasonId = $request->season_id;

        Log::info(
            __METHOD__ .
                ': Fetching leaderboard',
            [
                'season_id' => $seasonId,
            ]
        );

        $user = auth('sanctum')->user();

        if (
            auth('sanctum')->check() &&
            !$user->is_guest
        ) {

            Log::info(
                __METHOD__ .
                    ': Authenticated user leaderboard'
            );

            return $this->leaderboardService
                ->userGroupLeaderboard(
                    $user,
                    now(),
                    $seasonId
                );
        }

        Log::info(
            __METHOD__ .
                ': Public leaderboard requested'
        );

        return $this->leaderboardService
            ->publicLeaderboard($user);
    }
}
