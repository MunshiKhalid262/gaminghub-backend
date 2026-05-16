<?php

namespace App\Http\Controllers\API;

use App\Helpers\DbHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;
use App\Services\{TagService, RecommendationService, TranslationService, ImageService};
use App\Helpers\ApiResponse;
use App\Models\{ContentItem, ContentMedia, CreatorRequest, User, Interaction, Game};
use Illuminate\Support\Str;
use App\Constants\Role;

class ContentCreatorController extends Controller
{
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected RecommendationService $recommendationService;
    protected TranslationService $translationService;
    protected ImageService $imageService;

    public function __construct(S3StorageService $storage, TagService $tagService, RecommendationService $recommendationService, TranslationService $translationService, ImageService $imageService)
    {
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->recommendationService = $recommendationService;
        $this->translationService = $translationService;
        $this->imageService = $imageService;
    }

    public function index(Request $request)
    {
        try {
            // Validate request
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
                'dropdown' => 'sometimes|boolean',
            ]);

            // Dropdown Mode (Lightweight response)
            if ($request->boolean('dropdown')) {
                $contents = ContentItem::select('id', 'title', 'body')
                    ->where('status', 'active')
                    ->when($request->search, function ($q) use ($request) {
                        $q->where('title', 'like', '%' . $request->search . '%')
                            ->orWhere('body', 'like', '%' . $request->search . '%');
                    })
                    ->whereHas('created_by')
                    ->orderByDesc('created_at')
                    ->get()
                    ->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'title' => $item->title ?? $item->caption ?? 'Untitled',
                        ];
                    });

                return ApiResponse::success(
                    $contents,
                    $this->translationService->getTranslationForApiResponse('content_dropdown_fetched', 'messages')
                );
            }

            $user = auth('sanctum')->user() ?? null;
            if ($user) {
                $user->loadMissing('roles');
            }

            Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching content list...", [
                'user_id' => $user?->id,
                'page' => $request->get('page', 1),
                'per_page' => $request->get('per_page', 10),
            ]);

            // Base query (only active contents)
            $query = ContentItem::with(['tags', 'media', 'created_by:id,name,avatar,username,is_verified'])
                ->where('status', 'active')->whereHas('created_by');

            // ==========================
            // Recommendation Setup
            // ==========================
            $userTagNames = collect();
            if ($user && $user->hasRole(Role::USER)) {
                $userTagNames = $user->tags()->pluck('name');
            }

            // ==========================
            // Pagination Handling
            // ==========================
            if ($request->boolean('all')) {
                $contents = $query->orderByDesc('created_at')->get();
            } else {
                $perPage = (int) $request->get('per_page', 10);
                $page = (int) $request->get('page', 1);

                $recommended = collect();
                $fallback = collect();

                if ($userTagNames->isNotEmpty()) {
                    // Clone query for recommendation
                    $recommendationQuery = clone $query;
                    $this->recommendationService->apply($recommendationQuery, 'content_items', $userTagNames->all());

                    // Get recommended items for this page
                    $recommended = $recommendationQuery
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    // If not enough recommendations, fetch fallback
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
                    // No recommendation tags available
                    $query->orderByDesc('created_at');
                    $fallback = $query
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();
                }

                // Merge both sets
                $merged = $recommended->merge($fallback);

                // Maintain pagination structure
                $total = $query->count();
                $contents = new \Illuminate\Pagination\LengthAwarePaginator(
                    $merged,
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );
            }

            // Fetch all creator IDs followed by the current user (once)
            $followedCreatorIds = $user?->id
                ? DB::table('user_follows')
                ->where('user_id', $user->id)
                ->pluck('creator_id')
                ->toArray()
                : [];

            $likedContentIds = $user?->id
                ? DB::table('interactions')
                ->where('user_id', $user->id)
                ->where('type', 'like')
                ->pluck('interactionable_id')
                ->toArray()
                : [];

            // ==========================
            // Enrich Results
            // ==========================
            $collection = $contents instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $contents->getCollection()
                : $contents;

            $collection->each(function ($item) use ($user, $followedCreatorIds, $likedContentIds) {
                if ($user && $user->hasRole(Role::USER)) {
                    // Optional: Track views
                    DbHelper::logAndIncrement($item, 'list_view', $user->id);
                }

                // ====== Self Content Check ======
                $item->self_content = $user && $item->user_id === $user->id;


                // Check if the user liked it (from interactions table)
                $item->is_liked = in_array($item->id, $likedContentIds);

                // Legacy video URL
                try {
                    $item->video_url = $item->video_path
                        ? $this->storage->presignedDownloadUrl($item->video_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->video_url = null;
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed presigned video URL", ['error' => $e->getMessage()]);
                }

                // Legacy image URL
                try {
                    $item->image_url = $item->image_path
                        ? $this->storage->presignedDownloadUrl($item->image_path, config('app.aws_temp_url_expires'))
                        : null;
                } catch (\Throwable $e) {
                    $item->image_url = null;
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed presigned image URL", ['error' => $e->getMessage()]);
                }

                // Media list presigned URLs
                $item->media->each(function ($m) {
                    try {
                        $m->url = app()->make(S3StorageService::class)
                            ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                    } catch (\Throwable $e) {
                        Log::warning('Presign media failed in content list: ' . $e->getMessage(), ['media_id' => $m->id]);
                        $m->url = null;
                    }
                });
                $item->is_followed = false;
                // Creator avatar URL
                if ($item->relationLoaded('created_by') && $item->created_by) {
                    $creatorId = $item->created_by->id;
                    if ($user && $creatorId !== $user->id && in_array($creatorId, $followedCreatorIds)) {
                        $item->is_followed = true;
                    }
                    try {
                        $avatarPath = $item->created_by->avatar;
                        $item->created_by->avatar_url = $avatarPath
                            ? $this->storage->presignedDownloadUrl($avatarPath, config('app.aws_temp_url_expires'))
                            : null;
                    } catch (\Throwable $e) {
                        Log::warning('Presign avatar failed in content list: ' . $e->getMessage(), [
                            'user_id' => $item->created_by->id,
                        ]);
                        $item->created_by->avatar_url = null;
                    }
                }
            });

            Log::info(__METHOD__ . "(" . __LINE__ . "): Content list fetched successfully.");

            return ApiResponse::success($contents, $this->translationService->getTranslationForApiResponse('content_created', 'messages')); // TODO: Add content_fetched

        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Content List Error.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }

    /*
     * POST /api/v1/app/content-creator/content
     * Authentication: Required
     *
     * Logic:
     * - Validate input (description, tags, and Video file)
     * - Upload image to S3 (max 2MB)
     * - Create content_items record (type = video, status = active)
     * - Link or create tags dynamically
     * - Return content details (with S3 URL and tags)
     */
    public function store(Request $request)
    {
        try {
            if (Gate::denies('create', ContentItem::class)) {
                return ApiResponse::error('You are not authorized to create content.', 403);
            }

            $user = $request->user('sanctum');

            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }

            //Validate input
            $data = $request->validate([
                'description' => 'required|string',
                'type' => 'required|string|in:text,image,video',
                'game_id' => 'required|uuid|exists:games,id',
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:50',
                'videos' => 'nullable|array',
                'videos.*' => 'file|mimetypes:video/mp4|max:102400', // 100MB
                'images' => 'nullable|array',
                'images.*' => 'image|max:2048', // 2MB each 
            ]);

            DB::beginTransaction();

            $payload = [
                'id' => (string) Str::uuid(),
                'description' => $data['description'],
                'type' => $data['type'],
                'status' => 'active',
                'user_id' => $user->id,
                'game_id' => $data['game_id'],
            ];

            // Create content item record
            $content = ContentItem::create($payload);

            // Link or create tags dynamically
            if (!empty($data['tags'])) {
                $this->tagService->syncTags($content, $data['tags']);
            }

            $firstVideoPath = null;
            $firstImagePath = null;
            $createdMedia = [];

            // Upload videos
            if ($request->hasFile('videos')) {
                foreach ($request->file('videos') as $videoFile) {

                    // putFile returns path
                    $path = $this->storage->putFile('content/videos', $videoFile);

                    // remember first video for legacy column
                    if ($firstVideoPath === null) {
                        $firstVideoPath = $path;
                        $content->update(['video_path' => $firstVideoPath]);
                    }

                    // create content_media entry
                    $media = ContentMedia::create([
                        'id' => (string) Str::uuid(),
                        'content_id' => $content->id,
                        'file_path' => $path,
                        'type' => ContentMedia::TYPE_VIDEO,
                    ]);

                    $createdMedia[] = $media;
                }
            }

            // Upload images
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $imageFile) {

                    if (!str_starts_with($imageFile->getMimeType(), 'image/')) {
                        throw new \Exception('Invalid image file');
                    }

                    // 1. Optimize the image to WebP
                    $optimizedContent = $this->imageService->optimize(
                        $imageFile,
                        config('media.content.width', 1200),
                        config('media.content.height', 1200),
                        config('media.content.quality', 80)
                    );

                    // 2. Generate path and upload using raw binary put()
                    $path = 'content/images/' . Str::uuid() . '.webp';

                    $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                        'ContentType' => 'image/webp' // No public visibility to respect CloudFront
                    ]);

                    if (!$uploadSuccess) {
                        throw new \Exception("Failed to upload content image to S3");
                    }

                    if ($firstImagePath === null) {
                        $firstImagePath = $path;
                        $content->update(['image_path' => $firstImagePath]);
                    }

                    $media = ContentMedia::create([
                        'id' => (string) Str::uuid(),
                        'content_id' => $content->id,
                        'file_path' => $path,
                        'type' => ContentMedia::TYPE_IMAGE,
                    ]);

                    $createdMedia[] = $media;
                }
            }

            $createdMedia = collect($createdMedia)->map(function ($m) {
                try {
                    $m->url = app()->make(S3StorageService::class)
                        ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    Log::warning('Failed to generate presigned media URL for createdMedia: ' . $e->getMessage(), ['media_id' => $m->id]);
                    $m->url = null;
                }
                return $m;
            })->values()->all();

            DB::commit();

            $response = [
                'content' => $content,
                'media' => $createdMedia,
            ];

            return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('content_created', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Content creation failed: ' . $e->getMessage(), [
                'error' => $e->getTraceAsString(),
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Games list for content creation dropdown (search + pagination).
     */
    public function getGamesForDropdown(Request $request)
    {
        try {
            $request->validate([
                'search' => 'sometimes|string|max:255',
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
            ]);

            $query = Game::query()
                ->select(['id', 'title'])
                ->where('active', true)
                ->orderBy('title');

            if ($request->filled('search')) {
                $search = trim((string) $request->query('search'));
                $query->where('title', 'like', '%' . $search . '%');
            }

            if ($request->boolean('all')) {
                $games = $query->get();
            } else {
                $perPage = (int) $request->query('per_page', 20);
                $games = $query->paginate($perPage);
            }

            return ApiResponse::success(
                $games,
                $this->translationService->getTranslationForApiResponse('games_fetched', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('Fetch games for content dropdown failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Public related posts list by game for slider use-case.
     */
    public function relatedPosts(Request $request, string $game)
    {
        try {
            $request->validate([
                'per_page'   => 'sometimes|integer|min:1|max:30',
                'page'       => 'sometimes|integer|min:1',
                'search'     => 'sometimes|string|max:255',
                'exclude_id' => 'sometimes|uuid',
            ]);

            $gameExists = Game::query()
                ->where('id', $game)
                ->exists();

            if (!$gameExists) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('game_not_found', 'messages'),
                    404
                );
            }

            $perPage = (int) $request->query('per_page', 10);

            $query = ContentItem::query()
                ->with([
                    'created_by:id,name,avatar',
                    'media' => function ($q) {
                        $q->orderBy('created_at', 'asc');
                    }
                ])
                ->where('status', 'active')
                ->where('game_id', $game)
                ->whereHas('created_by')
                ->latest();

            if ($request->filled('search')) {
                $search = trim((string) $request->query('search'));

                $query->where(function ($q) use ($search) {
                    $q->where('description', 'like', '%' . $search . '%');
                });
            }

            if ($request->filled('exclude_id')) {
                $query->where('id', '!=', $request->query('exclude_id'));
            }

            $posts = $query->paginate($perPage);

            $items = collect($posts->items())
                ->map(function ($item) {

                    $primaryMedia = $item->media->first();

                    $primaryMediaPath = $item->image_path
                        ?: $primaryMedia?->file_path;

                    $primaryMediaType = $primaryMedia?->type ?? ContentMedia::TYPE_IMAGE;

                    $primaryMediaUrl = $this->generatePresignedUrl(
                        $primaryMediaPath,
                        'Failed to create primary media url for related post',
                        [
                            'content_id' => $item->id,
                        ]
                    );

                    $authorAvatarUrl = $this->generatePresignedUrl(
                        $item->created_by?->avatar,
                        'Failed to create author avatar url for related post',
                        [
                            'content_id' => $item->id,
                            'author_id'  => $item->created_by?->id,
                        ]
                    );

                    return [
                        'id'                   => $item->id,
                        'game_id'              => $item->game_id,
                        'title'                => Str::limit(
                            strip_tags((string) $item->description),
                            90,
                            '...'
                        ),
                        'description'          => $item->description,

                        // backward compatibility
                        'primary_image_url'   => $primaryMediaType === ContentMedia::TYPE_IMAGE
                            ? $primaryMediaUrl
                            : null,

                        // new fields
                        'primary_media_url'   => $primaryMediaUrl,
                        'primary_media_type'  => $primaryMediaType,

                        'author' => [
                            'name'       => $item->created_by?->name,
                            'avatar_url' => $authorAvatarUrl,
                        ],

                        'time_ago'      => optional($item->created_at)?->diffForHumans(),
                        'comment_count' => (int) ($item->comment ?? 0),
                        'like_count'    => (int) ($item->like ?? 0),
                    ];
                })
                ->values();

            return ApiResponse::success([
                'items' => $items,
                'pagination' => [
                    'current_page' => $posts->currentPage(),
                    'per_page'     => $posts->perPage(),
                    'total'        => $posts->total(),
                    'last_page'    => $posts->lastPage(),
                    'has_more'     => $posts->hasMorePages(),
                ],
            ], $this->translationService->getTranslationForApiResponse('content_created', 'messages'));
        } catch (ValidationException $e) {

            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {

            Log::error('Related posts fetch failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'game'  => $game,
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * Generate presigned download URL safely.
     */
    private function generatePresignedUrl(
        ?string $path,
        string $logMessage,
        array $context = []
    ): ?string {
        if (empty($path)) {
            return null;
        }

        try {
            return $this->storage->presignedDownloadUrl(
                $path,
                config('app.aws_temp_url_expires')
            );
        } catch (\Throwable $e) {

            Log::warning($logMessage, array_merge($context, [
                'error' => $e->getMessage(),
            ]));

            return null;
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
                'user_id' => 'sometimes|string|uuid',
            ]);

            $user = $request->user('sanctum');
            if ($request->has('user_id')) {
                $user = User::find($request->get('user_id'));
            }

            // Fetch the content item with relations (only active items)
            $contentItem = ContentItem::with(['tags', 'media', 'created_by'])
                ->where('status', 'active')
                ->where('id', $id)
                ->firstOrFail();

            // Optional detail view logging for authenticated users
            if ($user && $user->hasRole(Role::USER)) {
                DbHelper::logAndIncrement($contentItem, 'detail_view', $user->id);
            }

            // Check if the user liked it (from interactions table)
            $contentItem->is_liked = false;
            if ($user && $user->id) {
                $contentItem->is_liked = DB::table('interactions')
                    ->where('user_id', $user->id)
                    ->where('interactionable_id', $id)
                    ->where('type', 'like')
                    ->exists();
            }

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
     * GET /api/v1/app/content-items/me/list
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

                // Check if the user liked it (from interactions table)
                $item->is_liked = false;
                if ($user->id) {
                    $item->is_liked = DB::table('interactions')
                        ->where('user_id', $user)
                        ->where('interactionable_id', $item->id)
                        ->where('type', 'like')
                        ->exists();
                }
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


    public function update(Request $request, $id)
    {
        try {
            if (Gate::denies('update', ContentItem::class)) {
                return ApiResponse::error('You are not authorized to update this content.', 403);
            }
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }
            $user->loadMissing('roles');

            // Find content
            $content = ContentItem::with(['media', 'tags'])->where('id', $id)->first();

            if (!$content) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('content_not_found', 'messages'), 404);
            }

            // Authorization: allow owner or super admin
            $isOwner = $content->user_id === $user->id;
            $isAdmin = defined('App\Constants\Role::SUPER_ADMIN') && $user->hasRole(\App\Constants\Role::SUPER_ADMIN);
            if (!$isOwner && !$isAdmin) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('forbidden_delete_content', 'messages'), 403);
            }

            // Validate input (multipart/form-data)
            $data = $request->validate([
                'description' => 'sometimes|required|string',
                'type' => 'sometimes|required|string|in:text,image,video',
                'game_id' => 'sometimes|required|uuid|exists:games,id',
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:50',
                'videos' => 'nullable|array',
                'videos.*' => 'file|mimetypes:video/mp4|max:20480', // 20MB
                'images' => 'nullable|array',
                'images.*' => 'image|max:2048', // 2MB
                'remove_media_ids' => 'nullable|array',
                'remove_media_ids.*' => 'uuid',
            ]);


            DB::beginTransaction();

            // Update scalar fields if provided
            $updatePayload = [];
            if (array_key_exists('description', $data)) {
                $updatePayload['description'] = $data['description'];
            }
            if (array_key_exists('type', $data)) {
                $updatePayload['type'] = $data['type'];
            }
            if (array_key_exists('game_id', $data)) {
                $updatePayload['game_id'] = $data['game_id'];
            }
            if (!empty($updatePayload)) {
                $content->update($updatePayload);
            }


            // Sync tags (create or link using tagService)
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($content, $data['tags'] ?? []);
            }

            $createdMedia = [];

            // 1) Remove requested media (best-effort, but ensure they belong to this content)
            if (!empty($data['remove_media_ids'])) {
                $toRemove = ContentMedia::where('content_id', $content->id)
                    ->whereIn('id', $data['remove_media_ids'])
                    ->get();

                foreach ($toRemove as $m) {
                    try {
                        if (!empty($m->file_path)) {
                            $this->storage->delete($m->file_path);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Failed to delete media from S3 during update: ' . $e->getMessage(), [
                            'media_id' => $m->id,
                            'content_id' => $content->id
                        ]);
                    }
                    $m->delete();
                }
            }

            // 2) Upload new videos (append)
            if ($request->hasFile('videos')) {
                foreach ($request->file('videos') as $videoFile) {
                    $path = $this->storage->putFile('content/videos', $videoFile);

                    $media = ContentMedia::create([
                        'id' => (string) \Illuminate\Support\Str::uuid(),
                        'content_id' => $content->id,
                        'file_path' => $path,
                        'type' => ContentMedia::TYPE_VIDEO,
                    ]);
                    $createdMedia[] = $media;
                }
            }

            // 3) Upload new images (append)
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $imageFile) {

                    if (!str_starts_with($imageFile->getMimeType(), 'image/')) {
                        throw new \Exception('Invalid image file');
                    }

                    // Optimize the image
                    $optimizedContent = $this->imageService->optimize(
                        $imageFile,
                        config('media.content.width', 1200),
                        config('media.content.height', 1200),
                        config('media.content.quality', 80)
                    );

                    $path = 'content/images/' . Str::uuid() . '.webp';

                    $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                        'ContentType' => 'image/webp'
                    ]);

                    if (!$uploadSuccess) {
                        throw new \Exception("Failed to upload content image to S3");
                    }

                    ContentMedia::create([
                        'id' => (string) Str::uuid(),
                        'content_id' => $content->id,
                        'file_path' => $path,
                        'type' => ContentMedia::TYPE_IMAGE,
                    ]);
                }
            }

            $firstVideo = ContentMedia::where('content_id', $content->id)
                ->where('type', ContentMedia::TYPE_VIDEO)
                ->orderBy('created_at', 'asc')
                ->first();

            $firstImage = ContentMedia::where('content_id', $content->id)
                ->where('type', ContentMedia::TYPE_IMAGE)
                ->orderBy('created_at', 'asc')
                ->first();

            $content->update([
                'video_path' => $firstVideo ? $firstVideo->file_path : null,
                'image_path' => $firstImage ? $firstImage->file_path : null,
            ]);

            // Prepare media list (existing + newly created) for response and presign urls
            $allMedia = ContentMedia::where('content_id', $content->id)->get();

            $allMedia = $allMedia->map(function ($m) {
                try {
                    $m->url = app()->make(\App\Services\Storage\S3StorageService::class)
                        ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    Log::warning('Presign media failed in update: ' . $e->getMessage(), ['media_id' => $m->id]);
                    $m->url = null;
                }
                return $m;
            })->values()->all();

            DB::commit();

            // Reload tags & creator
            $content->load(['tags', 'created_by']);

            $response = [
                'content' => $content,
                'media' => $allMedia,
            ];

            return ApiResponse::success($response, $this->translationService->getTranslationForApiResponse('content_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Content update failed: ' . $e->getMessage(), [
                'content_id' => $id,
                'user_id' => $request->user('sanctum')?->id ?? null,
                'trace' => $e->getTraceAsString(),
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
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
            if (Gate::denies('delete', $content)) {
                return ApiResponse::error('You are not authorized to delete this content.', 403);
            }
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }
            $user->loadMissing('roles');

            // Authorization: only owner or super admin can delete
            $isOwner = $content->user_id === $user->id;
            $isAdmin = defined('App\Constants\Role::SUPER_ADMIN') && $user->hasRole(\App\Constants\Role::SUPER_ADMIN);

            if (!$isOwner && !$isAdmin) {
                return ApiResponse::error('Forbidden: you are not allowed to delete this content', 403);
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

    /**
     * List content items created by a specific user (by user_id).
     *
     * GET /api/v1/app/content-items/{user_id}/items
     */
    public function listByUserId(Request $request, $user_id)
    {
        try {
            $user = $request->user('sanctum');
            // Validate request params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:50',
                'page' => 'sometimes|integer|min:1',
                'all' => 'sometimes|boolean',
                'search' => 'sometimes|string|max:255',
                'type' => 'sometimes|string|in:text,image,video',
                'category' => 'sometimes|string|in:vr_sports,tutorials,live_streams',
                'request_status' => 'sometimes|boolean'
            ]);

            if ($request->boolean('request_status')) {
                $isCreator = $user->hasRole(Role::CREATOR);
                $hasPendingCreatorRequest = CreatorRequest::where('user_id', $user->id)
                    ->where('status', 'pending')
                    ->exists();

                $data = [
                    'is_creator' => $isCreator,
                    'creator_request_pending' => $hasPendingCreatorRequest,
                ];

                return ApiResponse::success($data, $this->translationService->getTranslationForApiResponse('creator_status_fetched', 'messages'));
            }

            // Ensure user exists
            $targetUser = User::find($user_id);
            if (!$targetUser) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_user', 'messages'), 404);
            }

            $likedContentIds = $user->id
                ? DB::table('interactions')
                ->where('user_id', $user->id)
                ->where('type', 'like')
                ->pluck('interactionable_id')
                ->toArray()
                : [];

            $isFollowed = DB::table('user_follows')
                ->where('user_id', $user->id)
                ->where('creator_id', $targetUser->id)
                ->exists();

            // Base query: only active contents from this user
            $query = ContentItem::with(['tags', 'media', 'created_by'])
                ->where('user_id', $user_id)
                ->where('status', 'active');

            // Apply filters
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

            // Sort by latest
            $query->orderBy('created_at', 'desc');

            // Pagination or all items
            if ($request->boolean('all')) {
                $items = $query->get();
            } else {
                $perPage = $request->get('per_page', 10);
                $items = $query->paginate($perPage);
            }

            // Enrich response data (similar to your original)
            foreach ($items as $item) {
                // Optional: Track views
                DbHelper::logAndIncrement($item, 'list_view', $user->id);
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

                // Presign media URLs
                $item->media->each(function ($m) {
                    try {
                        $m->url = app()->make(S3StorageService::class)
                            ->presignedDownloadUrl($m->file_path, config('app.aws_temp_url_expires'));
                    } catch (\Throwable $e) {
                        Log::warning('Presign media failed in listByUserId: ' . $e->getMessage(), ['media_id' => $m->id]);
                        $m->url = null;
                    }
                });

                // Created_by avatar
                if ($item->relationLoaded('created_by') && $item->created_by) {
                    try {
                        $avatarPath = $item->created_by->avatar;
                        $item->created_by->avatar_url = $avatarPath
                            ? $this->storage->presignedDownloadUrl($avatarPath, config('app.aws_temp_url_expires'))
                            : null;
                    } catch (\Throwable $e) {
                        Log::warning('Presign avatar failed in listByUserId: ' . $e->getMessage(), ['user_id' => $item->created_by->id]);
                        $item->created_by->avatar_url = null;
                    }
                }
                // Check if the user liked it (from interactions table)
                $item->is_liked = in_array($item->id, $likedContentIds);

                // is_followed flag
                $item->is_followed = $isFollowed;
                // ====== Self Content Check ======
                $item->self_content = $user && $item->user_id === $user->id;
            }

            return ApiResponse::success($items, $this->translationService->getTranslationForApiResponse('content_created', 'messages'));
        } catch (\Exception $e) {
            Log::error('List by user_id fetch error: ' . $e->getMessage(), [
                'user_id' => $user_id,
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }

    /**
     * Toggle like/unlike on a content item.
     *
     * POST /api/v1/app/content/{id}/like-toggle
     * Auth: required (sanctum)
     */
    public function toggleLike(Request $request, $id)
    {
        try {
            $user = $request->user('sanctum');

            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }

            $content = ContentItem::find($id);
            if (!$content) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('content_not_found', 'messages'), 404);
            }

            $interactionType = 'like';

            // Check if the user already liked this content
            $existing = Interaction::where('user_id', $user->id)
                ->where('interactionable_type', ContentItem::class)
                ->where('interactionable_id', $id)
                ->where('type', $interactionType)
                ->first();

            if ($existing) {
                // UNLIKE case → delete interaction + decrement count
                DB::transaction(function () use ($existing, $content, $interactionType) {
                    $existing->delete();

                    if ($content->{$interactionType} > 0) {
                        $content->decrement($interactionType);
                    }
                });

                $isLiked = false;
            } else {
                // LIKE case → reuse helper for logging + incrementing
                DB::transaction(function () use ($content, $user, $interactionType) {
                    DbHelper::logAndIncrement($content, $interactionType, $user->id);
                });

                $isLiked = true;
            }

            return ApiResponse::success([
                'is_liked' => $isLiked,
                'like_count' => (int) $content->refresh()->like,
            ], $this->translationService->getTranslationForApiResponse($isLiked ? 'content_liked' : 'content_unliked', 'messages'));
        } catch (\Exception $e) {
            Log::error('Like toggle failed: ' . $e->getMessage(), [
                'error' => [
                    'content_id' => $id,
                    'user_id' => $request->user('sanctum')?->id,
                    'trace' => $e->getTraceAsString(),
                ]
            ]);

            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }
}
