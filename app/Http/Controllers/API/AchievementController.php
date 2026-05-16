<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Models\UserAchievement;
use App\Helpers\ApiResponse;
use App\Services\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;

class AchievementController extends Controller
{
    public function __construct(protected TranslationService $translationService, protected S3StorageService $storage) {}

    // -------------------------------------------------------------------------
    // GET /achievements
    // All active achievements with earned status for the auth user
    // -------------------------------------------------------------------------

    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching achievements for user.", [
            'user_id' => $request->user_id ?? auth('sanctum')->user()?->id,
        ]);

        try {
            $request->validate([
                'per_page'    => 'sometimes|integer|min:1|max:100',
                'module'      => 'sometimes|string|in:' . implode(',', \App\Models\Achievement::MODULES),
                'action_type' => 'sometimes|string',
                'earned'      => 'sometimes|boolean', // filter by earned/unearned
            ]);

            $userId = auth('sanctum')->user()?->id ?? null;
            // Allow admin to specify user_id for see other users' achievements
            $userId = $request->user_id ? $request->user_id : $userId;

            // Fetch earned achievement IDs for this user in one query
            $earnedMap = UserAchievement::where('user_id', $userId)
                ->pluck('earned_at', 'achievement_id'); // [achievement_id => earned_at]

            $earnedIds = $earnedMap->keys()->toArray();

            $query = Achievement::active()
                ->when($request->filled('module'), fn($q) => $q->forModule($request->module))
                ->when($request->filled('action_type'), fn($q) => $q->forActionType($request->action_type))
                ->when($request->has('earned'), function ($q) use ($request, $earnedIds) {
                    $request->boolean('earned')
                        ? $q->whereIn('id', $earnedIds)
                        : $q->whereNotIn('id', $earnedIds);
                })

                // KEY PART: earned first
                ->orderByRaw(
                    empty($earnedIds)
                        ? '1' // fallback to avoid SQL error
                        : 'CASE WHEN id IN (' . implode(',', array_map(fn($id) => "'$id'", $earnedIds)) . ') THEN 0 ELSE 1 END'
                )
                ->orderBy('module')
                ->orderBy('points');

            $achievements = $query->paginate($request->get('per_page', 20));

            // Append earned metadata to each achievement
            $achievements->getCollection()->transform(function (Achievement $achievement) use ($earnedMap) {
                $achievement->applyTranslations();
                $achievement->setAttribute('is_earned',  $earnedMap->has($achievement->id));
                $achievement->setAttribute('earned_at',  $earnedMap->get($achievement->id));
                $achievement->icon =  $this->iconToPresignedUrl($achievement->icon);
                return $achievement;
            });

            return ApiResponse::success(
                $achievements,
                $this->translationService->getTranslationForApiResponse('achievement_list_fetched', 'messages')
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    private function iconToPresignedUrl(?string $icon): ?string
    {
        if (empty($icon)) {
            return null;
        }
        if (str_contains($icon, '://')) {
            return $icon;
        }
        $url = $this->storage->presignedDownloadUrl(
            $icon,
            config('app.aws_temp_url_expires')
        );
        return $url ?: null;
    }

    // -------------------------------------------------------------------------
    // GET /achievements/earned
    // Only achievements the auth user has earned (lightweight, for profile/badges)
    // -------------------------------------------------------------------------

    public function earned(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching earned achievements.", [
            'user_id' => auth('sanctum')->user()?->id,
        ]);

        try {
            $userId = auth('sanctum')->user()?->id;

            $earned = UserAchievement::where('user_id', $userId)
                ->with('achievement')
                ->orderByDesc('earned_at')
                ->paginate($request->get('per_page', 20));

            $earned->getCollection()->transform(function (UserAchievement $ua) {
                $ua->achievement?->applyTranslations();
                return [
                    'id'          => $ua->achievement?->id,
                    'code'        => $ua->achievement?->code,
                    'name'        => $ua->achievement?->name,
                    'description' => $ua->achievement?->description,
                    'module'      => $ua->achievement?->module,
                    'action_type' => $ua->achievement?->action_type,
                    'points'      => $ua->achievement?->points,
                    'icon'        => $ua->achievement?->icon,
                    'earned_at'   => $ua->earned_at,
                ];
            });

            return ApiResponse::success(
                $earned,
                $this->translationService->getTranslationForApiResponse('earned_achievements_fetched', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // GET /achievements/summary
    // Totals for profile header (total points, earned count, unread badge count)
    // -------------------------------------------------------------------------

    public function summary()
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching achievement summary.", [
            'user_id' => auth('sanctum')->user()?->id,
        ]);

        try {
            $userId = auth('sanctum')->user()?->id;

            $earned = UserAchievement::where('user_id', $userId)
                ->with('achievement:id,points,module')
                ->get();

            $totalPoints  = $earned->sum(fn($ua) => $ua->achievement?->points ?? 0);
            $earnedCount  = $earned->count();
            $unreadCount  = $earned->whereNull('notified_at')->count();
            $totalCount   = Achievement::active()->count();

            // Points breakdown per module
            $byModule = $earned
                ->groupBy(fn($ua) => $ua->achievement?->module)
                ->map(fn($group) => $group->sum(fn($ua) => $ua->achievement?->points ?? 0));

            return ApiResponse::success([
                'total_points'        => $totalPoints,
                'earned_count'        => $earnedCount,
                'total_count'         => $totalCount,
                'completion_percent'  => $totalCount > 0
                    ? round(($earnedCount / $totalCount) * 100, 1)
                    : 0,
                'unread_count'        => $unreadCount,
                'points_by_module'    => $byModule,
            ], $this->translationService->getTranslationForApiResponse('achievement_summary_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // POST /achievements/mark-notified
    // Mark unread (unnotified) earned achievements as notified
    // Called after the frontend shows the unlock toast/badge
    // -------------------------------------------------------------------------

    public function markNotified(Request $request)
    {
        try {
            $request->validate([
                'achievement_ids'   => 'sometimes|array',
                'achievement_ids.*' => 'uuid',
            ]);

            $userId = auth('sanctum')->user()?->id;

            $query = UserAchievement::where('user_id', $userId)->whereNull('notified_at');

            // If specific IDs passed, scope to those — otherwise mark all unread
            if ($request->filled('achievement_ids')) {
                $query->whereIn('achievement_id', $request->achievement_ids);
            }

            $updated = $query->update(['notified_at' => now()]);

            Log::info(__METHOD__ . ": Marked notified.", [
                'user_id' => $userId,
                'count'   => $updated,
            ]);

            return ApiResponse::success(
                ['marked' => $updated],
                $this->translationService->getTranslationForApiResponse('achievements_marked_notified', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
