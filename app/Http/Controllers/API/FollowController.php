<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\{User, ContentItem};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Constants\Role;

class FollowController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;

    public function __construct(S3StorageService $storage, TranslationService $translationService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
    }
    /**
     * Follow/Unfollow a creator
     */
    public function toggleFollow(Request $request, $creatorId)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Follow toggle for creator " . $creatorId);

        try {
            $user = $request->user('sanctum');

            if ($user->id === $creatorId) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 400); // TODO: Add cannot_follow_yourself
            }

            $creator = User::findOrFail($creatorId);

            $existing = DB::table('user_follows')
                ->where('user_id', $user->id)
                ->where('creator_id', $creatorId)
                ->first();

            DB::beginTransaction();

            if ($existing) {
                // Unfollow
                DB::table('user_follows')
                    ->where('id', $existing->id)
                    ->delete();

                // decrement the creator's followers_count
                $creator->decrement('followers_count');

                // decrement the user's following_count
                $user->decrement('following_count');
                $status = false;
                $message = 'Unfollowed successfully';
            } else {
                // Follow
                DB::table('user_follows')->insert([
                    'id' => \Str::uuid(),
                    'user_id' => $user->id,
                    'creator_id' => $creatorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // increment the creator's followers_count
                $creator->increment('followers_count');

                // increment the user's following_count
                $user->increment('following_count');
                $status = true;
                $message = 'Followed successfully';
            }
            DB::commit();

            return ApiResponse::success([
                'is_following' => $status,
                'follower_count' => $creator->followers_count,
            ], $message);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Follow toggle failed: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }

    /**
     * List creators followed by current user
     */
    public function followingList(Request $request)
    {
        try {
            $authUser = $request->user('sanctum');
            $targetUserId = $request->get('user_id', $authUser->id);
            $targetUser = User::findOrFail($targetUserId);
            $search = $request->get('search', '');

            $query = $targetUser->following()
                ->select('users.id', 'users.name', 'users.avatar', 'users.username', 'users.bio')
                ->withCount(['followers as followers_count', 'following as following_count', 'posts as posts_count']);
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('users.name', 'LIKE', "%{$search}%")
                        ->orWhere('users.username', 'LIKE', "%{$search}%");
                });
            }

            $following = $query->paginate($request->get('per_page', 10));
            $authFollowingIds = $authUser->following()->pluck('users.id')->toArray();

            foreach ($following as $user) {
                $user->is_followed = in_array($user->id, $authFollowingIds);
                try {
                    $user->avatar_url = $this->storage->presignedDownloadUrl(
                        $user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $user->avatar_url = null;
                }
            }

            return ApiResponse::success($following, $this->translationService->getTranslationForApiResponse('following_list_fetched', 'messages'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error('Error fetching following list: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List followers of a creator
     */
    public function followersList(Request $request)
    {
        try {
            $authUser = $request->user('sanctum');
            $targetUserId = $request->get('user_id', $authUser->id);
            $targetUser = User::findOrFail($targetUserId);
            $search = $request->get('search', '');

            $query = $targetUser->followers()
                ->select('users.id', 'users.name', 'users.avatar', 'users.username', 'users.bio')
                ->withCount(['followers as followers_count', 'following as following_count', 'posts as posts_count']);
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('users.name', 'LIKE', "%{$search}%")
                        ->orWhere('users.username', 'LIKE', "%{$search}%");
                });
            }
            $followers = $query->paginate($request->get('per_page', 10));

            $authFollowingIds = $authUser->following()->pluck('users.id')->toArray();
            foreach ($followers as $follower) {
                $follower->is_followed = in_array($follower->id, $authFollowingIds);
                try {
                    $follower->avatar_url = $this->storage->presignedDownloadUrl(
                        $follower->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $follower->avatar_url = null;
                }
            }

            return ApiResponse::success($followers, $this->translationService->getTranslationForApiResponse('followers_list_fetched', 'messages'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error('Error fetching followers list: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get the list of mutual followers between the authenticated user and the target user.
     *
     * @param \Illuminate\Http\Request $request The incoming HTTP request containing user context and optional filters.
     *      - user_id (int, optional): The target user's ID. Defaults to the authenticated user.
     *      - search (string, optional): Search term to filter mutual users by name or username.
     *      - per_page (int, optional): Number of results per page for pagination.
     * @return \Illuminate\Http\JsonResponse Returns a JSON response containing paginated mutual users and their details.
     */
    public function mutualList(Request $request)
    {
        try {
            $authUser = $request->user('sanctum');
            $targetUserId = $request->get('user_id', $authUser->id);
            $search = $request->get('search', '');

            if ($targetUserId == $authUser->id) {
                return ApiResponse::success(['mutuals' => []], $this->translationService->getTranslationForApiResponse('no_mutuals', 'messages'));
            }

            $authFollowingIds = $authUser->following()->pluck('users.id');
            $targetFollowingIds = User::findOrFail($targetUserId)->following()->pluck('users.id');
            $mutualIds = $authFollowingIds->intersect($targetFollowingIds);

            $query = User::whereIn('id', $mutualIds)
                ->select('users.id', 'users.name', 'users.avatar', 'users.username', 'users.bio')
                ->withCount(['followers as followers_count', 'following as following_count', 'posts as posts_count']);

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('users.name', 'LIKE', "%{$search}%")
                        ->orWhere('users.username', 'LIKE', "%{$search}%");
                });
            }

            $mutuals = $query->paginate($request->get('per_page', 10));
            $authFollowingIdsArray = $authFollowingIds->toArray();

            foreach ($mutuals as $user) {
                $user->is_followed = in_array($user->id, $authFollowingIdsArray);
                try {
                    $user->avatar_url = $this->storage->presignedDownloadUrl(
                        $user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $user->avatar_url = null;
                }
            }

            return ApiResponse::success([
                'mutuals' => $mutuals,
            ], 'Mutual users fetched successfully');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error('Error fetching mutual list: ' . $e->getMessage());
            return ApiResponse::error('Something went wrong while fetching mutual list', 500);
        }
    }

    /**
     * Check if user follows a creator
     */
    public function isFollowing(Request $request, $creatorId)
    {
        $user = $request->user('sanctum');

        $isFollowing = DB::table('user_follows')
            ->where('user_id', $user->id)
            ->where('creator_id', $creatorId)
            ->exists();

        return ApiResponse::success(['is_following' => $isFollowing], $this->translationService->getTranslationForApiResponse('follow_status_fetched', 'messages'));
    }

    /**
     * Suggest users to follow (excluding already-followed and self)
     */
    public function suggestedUsers(Request $request)
    {
        $user = $request->user('sanctum');

        try {
            $limit = $request->get('limit', 10);
            $search = $request->get('search', '');

            // Get the user's tags (interests)
            $userTagIds = $user->tags()->pluck('tags.id')->toArray();

            // Users the current user already follows
            $followingIds = DB::table('user_follows')
                ->where('user_id', $user->id)
                ->pluck('creator_id')
                ->toArray();

            // Base query
            $query = User::query()
                ->where('role', Role::USER)
                ->where('is_guest', false)
                ->with(['tags', 'followers', 'following'])
                ->select('id', 'name', 'username', 'bio', 'avatar', 'is_verified')
                ->withCount(['followers as followers_count', 'following as following_count', 'posts as posts_count']);

            // Always exclude self
            $query->where('id', '!=', $user->id);

            // Apply search
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            } else {
                // Only exclude followed users when NOT searching
                $query->whereNotIn('id', $followingIds);
            }

            $users = $query->paginate($request->get('per_page', 10));

            $suggestions = $users->map(function ($suggested) use ($user, $userTagIds) {

                // Interest Match Score
                $suggestedTagIds = $suggested->tags->pluck('id')->toArray();
                $commonCount = count(array_intersect($userTagIds, $suggestedTagIds));
                $totalCount = count(array_unique(array_merge($userTagIds, $suggestedTagIds))) ?: 1;
                $interestScore = $commonCount / $totalCount;

                // Bio Similarity Score
                $bioScore = 0;
                if ($user->bio && $suggested->bio) {
                    $bioWordsUser = collect(explode(' ', strtolower($user->bio)))->unique();
                    $bioWordsSuggested = collect(explode(' ', strtolower($suggested->bio)))->unique();
                    $commonBio = $bioWordsUser->intersect($bioWordsSuggested)->count();
                    $bioScore = $commonBio / max($bioWordsUser->count(), 1);
                }

                // Followers Score
                $followersScore = min($suggested->followers_count / 1000, 1);

                // Activity Score
                $postCount = ContentItem::where('user_id', $suggested->id)
                    ->where('status', 'active')
                    ->count();
                $activityScore = min($postCount / 50, 1);

                // Recency Score
                $latestPost = ContentItem::where('user_id', $suggested->id)
                    ->orderByDesc('created_at')
                    ->first();
                $recencyScore = 0;
                if ($latestPost) {
                    $days = now()->diffInDays($latestPost->created_at);
                    $recencyScore = max(0, 1 - ($days / 30));
                }

                // Weighted final score
                $finalScore = (
                    ($interestScore * 0.35) +
                    ($bioScore * 0.25) +
                    ($followersScore * 0.15) +
                    ($activityScore * 0.15) +
                    ($recencyScore * 0.10)
                );

                // Presigned Avatar URL
                try {
                    $suggested->avatar_url = $this->storage->presignedDownloadUrl(
                        $suggested->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $suggested->avatar_url = null;
                }

                // Determine if current user follows suggested user
                $suggested->is_followed = $suggested->followers->contains('id', $user->id);

                $suggested->score = round($finalScore, 3);
                return $suggested;
            });

            // Sort and limit
            $sorted = $suggestions->sortByDesc('score')->take($limit)->values();

            return ApiResponse::success($sorted, $this->translationService->getTranslationForApiResponse('suggested_users_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error('Suggested users fetch failed: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }
}
