<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\CommentLike;
use App\Models\ContentItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Helpers\ApiResponse;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;

class CommentController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;

    public function __construct(S3StorageService $storage, TranslationService $translationService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
    }
    /**
     * GET /comments/{content_item_id}
     * Fetch all comments & replies for a content item
     */
    public function index($content_item_id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching comments started...", ['content_item_id' => $content_item_id]);

        try {
            $user = auth()->user();

            $comments = Comment::with([
                'user:id,name,avatar,is_verified',
                'likes',
                'replies.user:id,name,avatar,is_verified',
                'replies.likes',
                'replies.replies' // recursive preload
            ])
                ->where('content_item_id', $content_item_id)
                ->whereNull('parent_id')
                ->orderBy('created_at', 'desc')
                ->get();

            $comments->map(function ($comment) use ($user) {
                $comment->is_liked = $user ? $comment->likes->contains('user_id', $user->id) : false;

                if (!empty($comment->user?->avatar)) {
                    try {
                        $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                            $comment->user->avatar,
                            config('app.aws_temp_url_expires')
                        );
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to generate presigned URL for comment user avatar.", [
                            'comment_id' => $comment->id,
                            'error' => $e->getMessage(),
                        ]);
                        $comment->user->avatar_url = null;
                    }
                }

                if ($comment->replies && $comment->replies->isNotEmpty()) {
                    $this->attachReplyAvatars($comment->replies, $user);
                }

                return $comment;
            });

            Log::info(__METHOD__ . "(" . __LINE__ . "): Comments fetched successfully.");
            return ApiResponse::success($comments);

        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Error fetching comments.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    // ========== Recursive avatar attachment ==========
    private function attachReplyAvatars($replies, $user)
    {
        $replies->map(function ($reply) use ($user) {
            $reply->is_liked = $user ? $reply->likes->contains('user_id', $user->id) : false;

            if (!empty($reply->user?->avatar)) {
                try {
                    $reply->user->avatar_url = $this->storage->presignedDownloadUrl(
                        $reply->user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to generate presigned URL for reply user avatar.", [
                        'reply_id' => $reply->id,
                        'error' => $e->getMessage(),
                    ]);
                    $reply->user->avatar_url = null;
                }
            }

            if ($reply->replies && $reply->replies->isNotEmpty()) {
                $this->attachReplyAvatars($reply->replies, $user);
            }

            return $reply;
        });
    }



    /**
     * POST /comments
     * Add a comment or reply
     */
    public function store(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Comment creation started...");
        try {
            DB::beginTransaction();

            $validated = $request->validate([
                'content_item_id' => 'required|uuid|exists:content_items,id',
                'content' => 'required|string|max:1000',
                'parent_id' => 'nullable|uuid|exists:comments,id',
            ]);
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.", $validated);

            $comment = Comment::create([
                'content_item_id' => $validated['content_item_id'],
                'user_id' => auth()->id(),
                'parent_id' => $validated['parent_id'] ?? null,
                'content' => $validated['content'],
                'like_count' => 0,
            ]);

            $content = ContentItem::find($validated['content_item_id']);
            $content->increment('comment');

            $comment->load([
                'user:id,name,avatar,is_verified',
                'parent:id,content,user_id',
                'parent.user:id,name'
            ]);

            // Attach presigned avatar URL for current user
            if (!empty($comment->user->avatar) && isset($this->storage)) {
                try {
                    $comment->user->avatar_url = $this->storage->presignedDownloadUrl(
                        $comment->user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to generate presigned URL for avatar.", [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Handle parent user avatar if available
            if ($comment->parent && !empty($comment->parent->user->avatar) && isset($this->storage)) {
                try {
                    $comment->parent->user->avatar_url = $this->storage->presignedDownloadUrl(
                        $comment->parent->user->avatar,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to generate presigned URL for parent avatar.", [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Comment created successfully.", ['comment_id' => $comment->id]);
            return ApiResponse::success($comment, $this->translationService->getTranslationForApiResponse('comment_added', 'messages'));

        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error($e->errors(), 422);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Comment creation failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('comment_failed', 'messages'), 500);
        }
    }

    /**
     * POST /comments/{id}/like
     * Like / Unlike a comment
     */
    public function toggleLike($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Like/Unlike process started for comment id " . $id);

        try {
            DB::beginTransaction();
            $user = auth()->user();
            $comment = Comment::findOrFail($id);

            $content = ContentItem::find($comment->content_item_id);


            $existing = CommentLike::where('comment_id', $id)
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                // Unlike
                $existing->delete();
                $content->decrement('comment_like');
                $comment->decrement('like_count');
                $action = 'unliked';
            } else {
                // Like
                CommentLike::create([
                    'comment_id' => $id,
                    'user_id' => $user->id,
                ]);
                $content->increment('comment_like');
                $comment->increment('like_count');
                $action = 'liked';
            }

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Comment {$action} successfully.", [
                'comment_id' => $id,
                'user_id' => $user->id
            ]);

            return ApiResponse::success([
                'comment_id' => $id,
                'action' => $action,
                'like_count' => $comment->like_count,
            ], $this->translationService->getTranslationForApiResponse("comment_{$action}_success", 'messages'));

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Like/Unlike failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * DELETE /comments/{id}
     * Delete a comment or reply
     */
    public function destroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting comment for comment id " . $id);

        try {
            DB::beginTransaction();

            $comment = Comment::where('id', $id)
                ->where('user_id', auth()->id())
                ->firstOrFail();
            $content = ContentItem::find($comment->content_item_id);
            $content->decrement('comment');
            $comment->delete();

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . "): Comment deleted successfully.", ['comment_id' => $id]);
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('comment_deleted', 'messages'));

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Comment deletion failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('comment_delete_failed', 'messages'), 500);
        }
    }
}
