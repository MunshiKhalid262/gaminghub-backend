<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\DbHelper;
use Illuminate\Http\Request;
use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;
use App\Services\{TagService, RecommendationService, TranslationService};
use App\Helpers\ApiResponse;
use App\Models\ContentItem;
use Illuminate\Support\Str;
use App\Models\ContentMedia;
use App\Constants\Role;

class AdminContentController extends Controller
{
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected RecommendationService $recommendationService;
    protected TranslationService $translationService;

    public function __construct(S3StorageService $storage, TagService $tagService, RecommendationService $recommendationService, TranslationService $translationService)
    {
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->recommendationService = $recommendationService;
        $this->translationService = $translationService;
    }
    public function index(Request $request)
    {
        try {
            // Validate request
            $request->validate([
                'status' => 'sometimes|string|in:active,inactive',
                'user_id' => 'sometimes|integer|exists:users,id',
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
                'dropdown' => 'sometimes|boolean',
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching admin content list...");

            // Dropdown Mode (Lightweight response)
            if ($request->boolean('dropdown')) {
                $contents = ContentItem::select('id', 'description')
                    ->where('status', 'active')
                    ->whereHas('created_by')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'title' => $item->description ?? 'Untitled',
                        ];
                    });

                return ApiResponse::success(
                    $contents,
                    $this->translationService->getTranslationForApiResponse('content_dropdown_fetched', 'messages')
                );
            }

            // ==========================
            // Base Query
            // ==========================
            $query = ContentItem::with(['tags', 'media', 'created_by:id,name,avatar,is_verified']);

            // Optional filters
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('user_id')) {
                $query->where('user_id', $request->user_id);
            }

            // ==========================
            // Fetch Records
            // ==========================
            if ($request->boolean('all')) {
                $contents = $query->orderByDesc('created_at')->get();
            } else {
                $contents = $query->orderByDesc('created_at')->paginate(
                    (int) $request->get('per_page', 10)
                );
            }

            // ==========================
            // Enrich URLs
            // ==========================
            $contents->each(function ($item) {
                try {
                    $item->video_url = $item->video_path
                        ? $this->storage->presignedDownloadUrl($item->video_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->video_url = null;
                }

                try {
                    $item->image_url = $item->image_path
                        ? $this->storage->presignedDownloadUrl($item->image_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->image_url = null;
                }

                $item->media->each(function ($m) {
                    try {
                        $m->url = $this->storage->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                    } catch (\Throwable $e) {
                        $m->url = null;
                    }
                });

                if ($item->created_by) {
                    try {
                        $item->created_by->avatar_url = $item->created_by->avatar
                            ? $this->storage->presignedDownloadUrl($item->created_by->avatar, config('app.aws_temp_url_expires'))
                            : null;
                    } catch (\Throwable $e) {
                        $item->created_by->avatar_url = null;
                    }
                }
            });

            Log::info(__METHOD__ . "(" . __LINE__ . "): Admin content list fetched successfully.");

            return ApiResponse::success($contents, $this->translationService->getTranslationForApiResponse('admin_content_list_fetched', 'messages'));
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Admin Content List Error.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }


    public function toggleStatus($id)
    {
        try {
            Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling content status...", ['content_id' => $id]);

            $content = ContentItem::findOrFail($id);

            // Toggle between active and inactive
            $oldStatus = $content->status;
            $newStatus = $oldStatus === 'active' ? 'inactive' : 'active';

            $content->update(['status' => $newStatus]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Content status updated.", [
                'content_id' => $content->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
            ]);

            return ApiResponse::success([
                'id' => $content->id,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
            ], "Content status updated successfully.");
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Content not found.", ['content_id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('content_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Toggle status error.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }


    /**
     * Display a single content item.
     *
     * GET /api/v1/app/content-items/{id}
     * Authentication: Required
     */
    public function display(Request $request, $id)
    {
        try {
            // Validate common pagination filters (kept for parity with index)
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
            ]);

            // $user = $request->user('sanctum');
            // $userId = $user?->id;

            // Fetch the content item with relations (only active items)
            $contentItem = ContentItem::with(['tags', 'media', 'created_by'])
                ->where('status', 'active')
                ->where('id', $id)
                ->firstOrFail();

            // Optional detail view logging for authenticated users
            // if ($user && $user->role == Role::USER) {
            //     // DbHelper::logAndIncrement($contentItem, 'detail_view', $userId);
            // }

            // Presign each media item
            $contentItem->media->each(function ($m) {
                try {
                    $m->url = app()->make(S3StorageService::class)
                        ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    Log::warning('Presign media failed in show: ' . $e->getMessage(), ['media_id' => $m->id]);
                    $m->url = null;
                }
            });

            // created_by avatar_url
            if ($contentItem->relationLoaded('created_by') && $contentItem->created_by) {
                try {
                    $avatarPath = $contentItem->created_by->avatar;
                    $contentItem->created_by->avatar_url = $avatarPath
                        ? $this->storage->presignedDownloadUrl($avatarPath, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    Log::warning('Presign avatar failed in show: ' . $e->getMessage(), ['user_id' => $contentItem->created_by->id]);
                    $contentItem->created_by->avatar_url = null;
                }
            }

            // likes_count: use stored column if available, otherwise aggregate
            // $contentItem->likes_count = isset($contentItem->likes_count) ? (int)$contentItem->likes_count : (int) DB::table('interactions')
            //     ->where('interactionable_type', ContentItem::class)
            //     ->where('interactionable_id', $contentItem->id)
            //     ->where('type', 'like')
            //     ->count();

            // is_liked: check interactions for current user
            // $contentItem->is_liked = false;
            // if ($user) {
            //     $contentItem->is_liked = (bool) DB::table('interactions')
            //         ->where('interactionable_type', ContentItem::class)
            //         ->where('interactionable_id', $contentItem->id)
            //         ->where('type', 'like')
            //         ->where('user_id', $user->id)
            //         ->exists();
            // }

            return ApiResponse::success($contentItem, $this->translationService->getTranslationForApiResponse('content_details_fetched', 'messages'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('content_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            Log::error('Content show error: ' . $e->getMessage(), ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }

    /**
     * List content items created by the authenticated user.
     *
     * GET /api/v1/app/my/content-items
     * Auth: required (sanctum)
     */
    public function show(Request $request)
    {
        try {
            $user = $request->user('sanctum');

            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }

            // Validate pagination / flags
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
                'search' => 'sometimes|string|max:255',
                'type' => 'sometimes|string|in:text,image,video',
                'category' => 'sometimes|string|in:vr_sports,tutorials,live_streams',
            ]);

            // Base query: only contents created by this user
            $query = ContentItem::with(['tags', 'media', 'created_by'])
                ->where('user_id', $user->id)
                ->where('status', 'active');

            // Filters
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'LIKE', "%{$search}%")
                        ->orWhere('description', 'LIKE', "%{$search}%");
                });
            }
            if ($request->filled('type')) {
                $query->where('type', $request->get('type'));
            }
            if ($request->filled('category')) {
                $query->where('category', $request->get('category'));
            }

            // Ordering
            $query->orderBy('created_at', 'desc');

            // Get results paginated or all
            if ($request->boolean('all')) {
                $items = $query->get();
            } else {
                $perPage = $request->get('per_page', 10);
                $items = $query->paginate($perPage);
            }

            // Prepare content IDs to compute is_liked in batch for current user
            $contentIds = collect($items)->pluck('id')->all();

            $userLikes = [];
            // if (!empty($contentIds)) {
            //     $userLikes = DB::table('interactions')
            //         ->whereIn('interactionable_id', $contentIds)
            //         ->where('interactionable_type', ContentItem::class)
            //         ->where('type', 'like')
            //         ->where('user_id', $user->id)
            //         ->pluck('interactionable_id')
            //         ->toArray();
            // }

            // Enrich items: presigned urls, legacy urls, avatar, likes_count & is_liked
            foreach ($items as $item) {
                // legacy single URLs
                try {
                    $item->video_url = $item->video_path
                        ? $this->storage->presignedDownloadUrl($item->video_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->video_url = null;
                }

                try {
                    $item->image_url = $item->image_path
                        ? $this->storage->presignedDownloadUrl($item->image_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->image_url = null;
                }

                // media presigned urls
                $item->media->each(function ($m) {
                    try {
                        $m->url = app()->make(S3StorageService::class)
                            ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                    } catch (\Throwable $e) {
                        Log::warning('Presign media failed in myContents: ' . $e->getMessage(), ['media_id' => $m->id]);
                        $m->url = null;
                    }
                });

                // created_by avatar_url (should be the same user, but keep general)
                if ($item->relationLoaded('created_by') && $item->created_by) {
                    try {
                        $avatarPath = $item->created_by->avatar;
                        $item->created_by->avatar_url = $avatarPath
                            ? $this->storage->presignedDownloadUrl($avatarPath, config('app.aws_temp_url_expires'))
                            : null;
                    } catch (\Throwable $e) {
                        Log::warning('Presign avatar failed in myContents: ' . $e->getMessage(), ['user_id' => $item->created_by->id]);
                        $item->created_by->avatar_url = null;
                    }
                }

                // likes_count: use stored column if present, else aggregate
                // $item->likes_count = isset($item->likes_count)
                //     ? (int) $item->likes_count
                //     : (int) DB::table('interactions')
                //         ->where('interactionable_type', ContentItem::class)
                //         ->where('interactionable_id', $item->id)
                //         ->where('type', 'like')
                //         ->count();

                // is_liked: whether the current user liked their own content (batch checked)
                // $item->is_liked = in_array($item->id, $userLikes);
            }

            return ApiResponse::success($items, $this->translationService->getTranslationForApiResponse('my_content_items_fetched', 'messages'));
        } catch (\Exception $e) {
            Log::error('My content items fetch error: ' . $e->getMessage(), [
                'user_id' => $request->user('sanctum')?->id ?? null,
                'trace' => $e->getTraceAsString()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }


    /**
     * Delete a content item created by the authenticated user.
     * DELETE /api/v1/app/content-items/{content}
     * Auth: required (sanctum)
     */
    public function destroy(Request $request, ContentItem $content)
    {
        try {
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }
            $user->loadMissing('roles');

            // Authorization: only owner or super admin can delete
            $isOwner = $content->user_id === $user->id;
            $isAdmin = defined('App\Constants\Role::SUPER_ADMIN') && $user->hasRole(Role::SUPER_ADMIN);

            if (!$isOwner && !$isAdmin) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('forbidden_delete_content', 'messages'), 403);
            }

            DB::beginTransaction();

            // Reload relations we will operate on
            $content->load(['media', 'tags']);

            // 1) Delete media files from S3 (best-effort — log failures)
            foreach ($content->media ?? [] as $media) {
                try {
                    if (!empty($media->file_path)) {
                        $this->storage->delete($media->file_path);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Failed to delete content media from S3', [
                        'media_id' => $media->id,
                        'file_path' => $media->file_path,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            ContentMedia::where('content_id', $content->id)->delete();

            // try {
            //     Interaction::where('interactionable_type', ContentItem::class)
            //         ->where('interactionable_id', $content->id)
            //         ->delete();
            // } catch (\Throwable $e) {
            //     Log::warning('Failed to delete interactions for content', [
            //         'content_id' => $content->id,
            //         'error' => $e->getMessage(),
            //     ]);
            // }

            // 4) Detach tags (if morph relation exists)
            // try {
            //     if (method_exists($content, 'tags')) {
            //         $content->tags()->detach();
            //     }
            // } catch (\Throwable $e) {
            //     Log::warning('Failed to detach tags for content', [
            //         'content_id' => $content->id,
            //         'error' => $e->getMessage(),
            //     ]);
            // }

            // 5) Delete legacy single files referenced on content row (video_path / image_path)
            // try {
            //     if (!empty($content->video_path)) {
            //         $this->storage->delete($content->video_path);
            //     }
            //     if (!empty($content->image_path)) {
            //         $this->storage->delete($content->image_path);
            //     }
            // } catch (\Throwable $e) {
            //     Log::warning('Failed to delete legacy content files from S3', [
            //         'content_id' => $content->id,
            //         'error' => $e->getMessage(),
            //     ]);
            // }

            // 6) Delete content row (soft-delete if model uses SoftDeletes, otherwise hard delete)
            $content->delete();

            DB::commit();

            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('content_deleted', 'messages'));
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Content delete error', [
                'content_id' => $content->id ?? null,
                'user_id' => $request->user('sanctum')?->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }
}
