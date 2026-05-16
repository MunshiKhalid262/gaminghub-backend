<?php

namespace App\Http\Controllers\API\Podcast;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Podcast;
use App\Models\PodcastComment;
use App\Models\PodcastCommentLike;
use App\Models\PodcastLike;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;

class PodcastEngagementController extends Controller
{
    protected TranslationService $translationService;
    protected S3StorageService $storage;


    public function __construct(TranslationService $translationService, S3StorageService $storage)
    {
        $this->translationService = $translationService;
        $this->storage = $storage;
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Find a published podcast or return a 404 ApiResponse.
     * Returns the podcast on success, or an ApiResponse on failure.
     */
    private function findPublishedPodcast(string $podcastId): Podcast
    {
        $podcast = Podcast::where('id', $podcastId)
            ->where('status', Podcast::STATUS_APPROVED)
            ->where('is_active', true)
            ->first();

        if (! $podcast) {
            throw new ModelNotFoundException("Podcast not found or not published.");
        }

        return $podcast;
    }

    // ─── Podcast Likes ────────────────────────────────────────────────────────

    /**
     * POST  /podcast-creator/podcasts/{podcastId}/like
     * Toggle like on a podcast — like if not liked, unlike if already liked.
     */
    public function toggleLike(Request $request, string $podcastId)
    {
        try {
            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast; // returns the 404 ApiResponse
            }

            $userId = $request->user()->id;

            $existing = PodcastLike::where('podcast_id', $podcastId)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                $existing->delete();
                $liked = false;
                $message = $this->translationService->getTranslationForApiResponse('podcast_unliked', 'messages');
            } else {
                PodcastLike::create([
                    'podcast_id' => $podcastId,
                    'user_id'    => $userId,
                ]);
                $liked = true;
                $message = $this->translationService->getTranslationForApiResponse('podcast_liked', 'messages');
            }

            $totalLikes = PodcastLike::where('podcast_id', $podcastId)->count();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast like toggled', [
                'podcast_id' => $podcastId,
                'user_id'    => $userId,
                'liked'      => $liked,
            ]);

            return ApiResponse::success([
                'liked'       => $liked,
                'total_likes' => $totalLikes,
            ], $message);
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Podcast Comments ─────────────────────────────────────────────────────

    /**
     * GET  /podcast-creator/podcasts/{podcastId}/comments
     * List paginated comments on a published podcast (latest first).
     * Publicly accessible — no auth required.
     */
    public function listComments(Request $request, string $podcastId)
    {
        try {
            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            $userId = auth('sanctum')->user()?->id;

            $query = PodcastComment::with('user:id,name,avatar')
                ->withCount('likes')
                ->where('podcast_id', $podcastId);

            if ($userId) {
                $query->withExists([
                    'likes as is_liked' => function ($q) use ($userId) {
                        $q->where('user_id', $userId);
                    }
                ]);
            }

            $comments = $query->latest()->paginate($request->get('per_page', 20));

            $comments->getCollection()->transform(function ($comment) use ($userId) {

                if ($comment->user && $comment->user->avatar) {
                    $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                        $comment->user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                }

                $comment->is_liked = $userId ? (bool) ($comment->is_liked ?? false) : false;
                $comment->can_edit = $userId ? $comment->user_id === $userId : false;

                return $comment;
            });

            return ApiResponse::success(
                $comments,
                $this->translationService->getTranslationForApiResponse('comments_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * POST  /podcast-creator/podcasts/{podcastId}/comments
     * Add a comment to a published podcast.
     */
    public function addComment(Request $request, string $podcastId)
    {
        try {
            DB::beginTransaction();

            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            $data = $request->validate([
                'body' => 'required|string|max:1000',
            ]);

            $comment = PodcastComment::create([
                'podcast_id' => $podcastId,
                'user_id'    => $request->user()->id,
                'body'       => $data['body'],
            ]);

            DB::commit();

            $comment->load('user:id,name,avatar');
            $comment->loadCount('likes');

            // add avatar_url
            if ($comment->user && $comment->user->avatar) {
                $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                    $comment->user->avatar,
                    config('app.aws_temp_url_expires')
                );
            }

            Log::info(__METHOD__ . '(' . __LINE__ . '): Comment added', [
                'comment_id' => $comment->id,
                'podcast_id' => $podcastId,
                'user_id'    => $request->user()->id,
            ]);

            return ApiResponse::success(
                $comment,
                $this->translationService->getTranslationForApiResponse('comment_added', 'messages'),
                201
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * PUT  /podcast-creator/podcasts/{podcastId}/comments/{commentId}
     * Update own comment. Only the comment owner can update.
     */
    public function updateComment(Request $request, string $podcastId, string $commentId)
    {
        try {
            DB::beginTransaction();

            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            $comment = PodcastComment::where('id', $commentId)
                ->where('podcast_id', $podcastId)
                ->first();

            if (! $comment) {
                return ApiResponse::error('Comment not found.', 404);
            }

            if ($comment->user_id !== $request->user()->id) {
                return ApiResponse::error('You are not authorized to update this comment.', 403);
            }

            $data = $request->validate([
                'body' => 'required|string|max:1000',
            ]);

            $comment->update(['body' => $data['body']]);

            DB::commit();

            $comment->load('user:id,name,avatar');
            $comment->loadCount('likes');

            // add avatar_url
            if ($comment->user && $comment->user->avatar) {
                $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                    $comment->user->avatar,
                    config('app.aws_temp_url_expires')
                );
            }

            Log::info(__METHOD__ . '(' . __LINE__ . '): Comment updated', [
                'comment_id' => $commentId,
                'user_id'    => $request->user()->id,
            ]);

            return ApiResponse::success(
                $comment,
                $this->translationService->getTranslationForApiResponse('comment_updated', 'messages')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * DELETE  /podcast-creator/podcasts/{podcastId}/comments/{commentId}
     * Soft-delete own comment. Only the comment owner can delete.
     */
    public function deleteComment(Request $request, string $podcastId, string $commentId)
    {
        try {
            DB::beginTransaction();

            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            $comment = PodcastComment::where('id', $commentId)
                ->where('podcast_id', $podcastId)
                ->first();

            if (! $comment) {
                return ApiResponse::error('Comment not found.', 404);
            }

            if ($comment->user_id !== $request->user()->id) {
                return ApiResponse::error('You are not authorized to delete this comment.', 403);
            }

            $comment->delete();

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Comment deleted', [
                'comment_id' => $commentId,
                'user_id'    => $request->user()->id,
            ]);

            return ApiResponse::success(
                null,
                $this->translationService->getTranslationForApiResponse('comment_deleted', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Comment Likes ────────────────────────────────────────────────────────

    /**
     * POST  /podcast-creator/podcasts/{podcastId}/comments/{commentId}/like
     * Toggle like on a comment — like if not liked, unlike if already liked.
     */
    public function toggleCommentLike(Request $request, string $podcastId, string $commentId)
    {
        try {
            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            // Ensure comment belongs to this podcast and is not soft-deleted
            $comment = PodcastComment::where('id', $commentId)
                ->where('podcast_id', $podcastId)
                ->first();

            if (! $comment) {
                return ApiResponse::error('Comment not found.', 404);
            }

            $userId = $request->user()->id;

            $existing = PodcastCommentLike::where('comment_id', $commentId)
                ->where('user_id', $userId)
                ->first();

            if ($existing) {
                $existing->delete();
                $liked = false;
                $message = $this->translationService->getTranslationForApiResponse('comment_unliked', 'messages');
            } else {
                PodcastCommentLike::create([
                    'comment_id' => $commentId,
                    'user_id'    => $userId,
                ]);
                $liked = true;
                $message = $this->translationService->getTranslationForApiResponse('comment_liked', 'messages');
            }

            $totalLikes = PodcastCommentLike::where('comment_id', $commentId)->count();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Comment like toggled', [
                'comment_id' => $commentId,
                'user_id'    => $userId,
                'liked'      => $liked,
            ]);

            return ApiResponse::success([
                'liked'       => $liked,
                'total_likes' => $totalLikes,
            ], $message);
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Share ────────────────────────────────────────────────────────────────

    /**
     * GET  /podcast-creator/podcasts/{podcastId}/share
     * Generate shareable links for a published podcast.
     * Publicly accessible — no auth required.
     */
    public function share(Request $request, string $podcastId)
    {
        try {
            $podcast = $this->findPublishedPodcast($podcastId);

            if (! $podcast instanceof Podcast) {
                return $podcast;
            }

            $webUrl   = config('app.frontend_url') . '/podcasts/' . $podcast->id;
            $deepLink = config('app.deep_link_scheme') . '://podcasts/' . $podcast->id;

            return ApiResponse::success([
                'podcast_id' => $podcast->id,
                'title'      => $podcast->title,
                'web_url'    => $webUrl,
                'deep_link'  => $deepLink,
            ], $this->translationService->getTranslationForApiResponse('podcast_share_link_generated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($e->getMessage(), 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
