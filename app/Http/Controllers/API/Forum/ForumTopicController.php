<?php

namespace App\Http\Controllers\API\Forum;

use App\Http\Controllers\Controller;
use App\Models\ForumTopic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Helpers\ApiResponse;
use App\Http\Resources\ForumTopicListResource;
use Illuminate\Validation\ValidationException;
use App\Services\TranslationService;
use App\Services\OpenAIService;
use App\Services\Storage\S3StorageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Resources\ForumTopicShowResource;
use App\Models\ForumTag;
use App\Models\Tag;
use App\Models\ForumTopicImage;
use App\Services\Ads\AdResolverService;
use App\Services\Forum\RelatedTopicService;
use App\Services\ImageService;

class ForumTopicController extends Controller
{
    public function __construct(
        protected TranslationService $translationService,
        protected S3StorageService $storage,
        protected OpenAIService $openAIService,
        protected AdResolverService $adResolver,
        protected RelatedTopicService $relatedTopicService,
        protected ImageService $imageService,
    ) {}

    public function store(Request $request)
    {
        Log::info('Forum topic creation started');

        try {
            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:forum_topics,title',
                'body'  => 'nullable|string',
                'media' => 'nullable|array',
                'media.*.title' => 'nullable|string|max:255',
                'media.*.file' => 'required|file|max:10240', // 10MB
                'media.*.file_type' => 'required|in:image,video',
                'status' => 'nullable|in:draft,pending',
                'tags' => 'nullable|array',
                // Accept UUID from either forum_tags OR general tags table
                // We'll resolve it in code to a ForumTag (create if needed)
                'tags.*.id' => 'nullable|uuid',
                'tags.*.name' => 'required_without:tags.*.id|string|max:50',

            ]);

            // AI Moderation
            $moderation = $this->openAIService->moderateContent(
                $data['title'],
                $data['body'] ?? null
            );

            $status = match ($moderation['decision']) {
                'approved'        => 'approved',
                'pending_review'  => 'pending',
                'rejected'        => 'rejected',
            };

            if ($moderation['decision'] === 'rejected') {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse(
                        'content_not_allowed',
                        'messages'
                    ),
                    403
                );
            }


            // Ensure locale is coming from middleware
            $locale = app()->getLocale();

            Log::info('Validated forum topic data for locale: ' . $locale . 'by  user ID: ' . Auth::id());

            $topic = ForumTopic::create([
                'user_id' => Auth::id(),
                'locale'  => $locale,
                'title'   => $data['title'],
                'slug'    => Str::slug($data['title']),
                'body'    => $data['body'] ?? null,
                'status'  => ($data['status'] ?? null) === 'draft' ? 'draft' : $status,
                'ai_decision' => $moderation['decision'],
                'ai_reason'   => $moderation['reason'],
            ]);

            // Handle image uploads
            if (!empty($data['media'])) {
                foreach ($data['media'] as $imageData) {
                    $file = $imageData['file'];
                    $type = $imageData['file_type']; // image | video
                    $mediaUrl = null;

                    if ($type === 'image') {
                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file');
                        }

                        // Optimize Image
                        $optimizedContent = $this->imageService->optimize(
                            $file,
                            config('media.forum.width', 1200),
                            config('media.forum.height', 800),
                            config('media.forum.quality', 80)
                        );

                        $filename = 'forum/images/' . Str::uuid() . '.webp';
                        $uploadSuccess = $this->storage->put(
                            $filename,
                            $optimizedContent,
                            [
                                'ContentType' => 'image/webp',
                            ]
                        );

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload forum image to S3");
                        }

                        $mediaUrl = $this->storage->publicUrl($filename);
                    } elseif ($type === 'video') {
                        if (!str_starts_with($file->getMimeType(), 'video/')) {
                            throw new \Exception('Invalid video file');
                        }

                        // Raw upload for video
                        $key = $this->storage->putVideo('forum/videos', $file);
                        $mediaUrl = $this->storage->publicUrl($key);
                    }

                    ForumTopicImage::create([
                        'topic_id' => $topic->id,
                        'title'    => $imageData['title'] ?? null,
                        'image'    => $mediaUrl,
                        'type'     => $type,
                    ]);
                }
            }

            // Handle tags
            $tagIds = [];

            if (!empty($data['tags'])) {
                foreach ($data['tags'] as $idx => $tagData) {

                    // Existing tag
                    if (!empty($tagData['id'])) {
                        // 1) forum tag id
                        $forumTag = ForumTag::find($tagData['id']);
                        if ($forumTag) {
                            $tagIds[] = $forumTag->id;
                            continue;
                        }

                        // 2) general tag id (used by TagSelect in profile)
                        $generalTag = Tag::find($tagData['id']);
                        if ($generalTag) {
                            $slug = Str::slug($generalTag->name);
                            $forumTag = ForumTag::firstOrCreate(
                                ['slug' => $slug],
                                [
                                    'id' => (string) Str::uuid(),
                                    'name' => $generalTag->name,
                                    'created_by' => Auth::id(),
                                ]
                            );
                            $tagIds[] = $forumTag->id;
                            continue;
                        }

                        throw ValidationException::withMessages([
                            "tags.$idx.id" => ["The selected tags.$idx.id is invalid."],
                        ]);
                    }

                    // New tag
                    $slug = Str::slug($tagData['name']);

                    $tag = ForumTag::firstOrCreate(
                        ['slug' => $slug],
                        [
                            'id' => (string) Str::uuid(),
                            'name' => $tagData['name'],
                            'created_by' => Auth::id(),
                        ]
                    );

                    $tagIds[] = $tag->id;
                }

                // forum_topic_tags has UUID primary key `id`, so we must set it explicitly
                $syncData = collect($tagIds)->mapWithKeys(function ($tagId) {
                    return [$tagId => ['id' => (string) Str::uuid()]];
                })->toArray();

                $topic->tags()->sync($syncData);
            }

            DB::commit();

            Log::info('Forum topic created successfully with ID: ' . $topic->id);

            return ApiResponse::success(
                $topic->load(['images', 'tags']),
                $this->translationService->getTranslationForApiResponse('topic_create_success', 'messages')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Forum topic creation failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function update(Request $request, $id)
    {
        $topic = ForumTopic::findOrFail($id);
        Log::info('Forum topic update started', [
            'topic_id' => $topic->id,
            'user_id' => auth('sanctum')->id(),
        ]);

        try {
            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'sometimes|string|max:255|unique:forum_topics,title,' . $topic->id,
                'body'  => 'nullable|string',

                'media' => 'nullable|array',
                'media.*.id' => 'nullable|int|exists:forum_topic_images,id',
                'media.*.title' => 'nullable|string|max:255',
                'media.*.file' => 'nullable|file|max:20480', // 20MB
                'media.*.file_type' => 'required_with:media.*.file|in:image,video',
                'status' => 'required|in:draft,pending',
                'tags' => 'nullable|array',
                // Accept UUID from either forum_tags OR general tags table
                // We'll resolve it in code to a ForumTag (create if needed)
                'tags.*.id' => 'nullable|uuid',
                'tags.*.name' => 'required_without:tags.*.id|string|max:50',

            ]);

            Log::info('Validated forum topic update request', [
                'topic_id' => $topic->id
            ]);

            /** -----------------------------------------
             * Update Topic Core Fields
             * ----------------------------------------*/
            $topic->update([
                'title' => $data['title'] ?? $topic->title,
                'slug'  => isset($data['title']) ? Str::slug($data['title']) : $topic->slug,
                'body'  => $data['body'] ?? $topic->body,

                // Mandatory resets
                'status'     => $data['status'] ?? $topic->status,
                'is_flagged' => false,
                'is_hidden'  => false,
            ]);

            /** -----------------------------------------
             * Handle Media Update
             * ----------------------------------------*/
            if ($request->has('media')) {
                $incomingIds = collect($request->media)->pluck('id')->filter()->toArray();

                // Delete removed media
                $toDelete = $topic->images()->whereNotIn('id', $incomingIds)->get();
                foreach ($toDelete as $media) {
                    try {
                        $this->deleteFromS3UsingUrl($media->image);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to delete media file', [
                            'media_id' => $media->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                    $media->delete();
                }

                // Add / Update media
                foreach ($request->media as $mediaData) {
                    // Update existing media (title only)
                    if (!empty($mediaData['id']) && empty($mediaData['file'])) {
                        $topic->images()
                            ->where('id', $mediaData['id'])
                            ->update(['title' => $mediaData['title'] ?? null]);
                    }

                    // Add new media
                    if (!empty($mediaData['file'])) {
                        $file = $mediaData['file'];
                        $type = $mediaData['file_type'];
                        $mediaUrl = null;

                        if ($type === 'image') {
                            if (!str_starts_with($file->getMimeType(), 'image/')) {
                                throw new \Exception('Invalid image file');
                            }

                            $optimizedContent = $this->imageService->optimize(
                                $file,
                                config('media.forum.width', 1200),
                                config('media.forum.height', 800),
                                config('media.forum.quality', 80)
                            );

                            $filename = 'forum/images/' . Str::uuid() . '.webp';
                            $uploadSuccess = $this->storage->put($filename, $optimizedContent);

                            if (!$uploadSuccess) {
                                throw new \Exception("Failed to upload forum image to S3");
                            }

                            $mediaUrl = $this->storage->publicUrl($filename);
                        } elseif ($type === 'video') {
                            if (!str_starts_with($file->getMimeType(), 'video/')) {
                                throw new \Exception('Invalid video file');
                            }

                            $key = $this->storage->putVideo('forum/videos', $file);
                            $mediaUrl = $this->storage->publicUrl($key);
                        }

                        $topic->images()->create([
                            'topic_id' => $topic->id,
                            'title' => $mediaData['title'] ?? null,
                            'image' => $mediaUrl,
                            'type'  => $type,
                        ]);
                    }
                }
            }

            /** -----------------------------------------
             * Handle Tags
             * ----------------------------------------*/
            if ($request->has('tags')) {

                $tagIds = [];

                foreach ($data['tags'] as $idx => $tagData) {

                    if (!empty($tagData['id'])) {
                        $forumTag = ForumTag::find($tagData['id']);
                        if ($forumTag) {
                            $tagIds[] = $forumTag->id;
                            continue;
                        }

                        $generalTag = Tag::find($tagData['id']);
                        if ($generalTag) {
                            $slug = Str::slug($generalTag->name);
                            $forumTag = ForumTag::firstOrCreate(
                                ['slug' => $slug],
                                [
                                    'id' => (string) Str::uuid(),
                                    'name' => $generalTag->name,
                                    'created_by' => Auth::id(),
                                ]
                            );
                            $tagIds[] = $forumTag->id;
                            continue;
                        }

                        throw ValidationException::withMessages([
                            "tags.$idx.id" => ["The selected tags.$idx.id is invalid."],
                        ]);
                    }

                    $slug = Str::slug($tagData['name']);

                    $tag = ForumTag::firstOrCreate(
                        ['slug' => $slug],
                        [
                            'id' => (string) Str::uuid(),
                            'name' => $tagData['name'],
                            'created_by' => Auth::id(),
                        ]
                    );

                    $tagIds[] = $tag->id;
                }

                // forum_topic_tags has UUID primary key `id`, so we must set it explicitly
                $syncData = collect($tagIds)->mapWithKeys(function ($tagId) {
                    return [$tagId => ['id' => (string) Str::uuid()]];
                })->toArray();

                $topic->tags()->sync($syncData);
            }

            DB::commit();

            Log::info('Forum topic updated successfully', [
                'topic_id' => $topic->id
            ]);

            return ApiResponse::success(
                $topic->load(['images', 'tags']),
                $this->translationService->getTranslationForApiResponse(
                    'topic_update_success',
                    'messages'
                )
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Forum topic update failed', [
                'topic_id' => $topic->id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'something_went_wrong',
                    'messages'
                ),
                500
            );
        }
    }

    public function destroy(ForumTopic $topic)
    {
        $userId = Auth::id();
        if ($topic->user_id !== $userId) {
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('unauthorized', 'messages'),
                403
            );
        }

        Log::info('Forum topic deletion started for topic ID: ' . $topic->id . ' by user ID: ' . $userId);

        try {
            DB::beginTransaction();

            /** -----------------------------------------
             * Delete Topic Media (S3 + DB)
             * ----------------------------------------*/
            $mediaItems = $topic->images()->get();

            foreach ($mediaItems as $media) {
                try {
                    if (!empty($media->image)) {
                        $this->deleteFromS3UsingUrl($media->image);
                    }
                } catch (\Throwable $e) {
                    Log::warning('Failed to delete forum media from storage',);
                }

                $media->delete();
            }

            /** -----------------------------------------
             * Delete Related Comments
             * ----------------------------------------*/
            if (method_exists($topic, 'comments')) {
                $topic->comments()->delete();
            }

            /** -----------------------------------------
             * Delete Related Votes
             * ----------------------------------------*/
            if (method_exists($topic, 'votes')) {
                $topic->votes()->delete();
            }

            /** -----------------------------------------
             * Delete Related Reports / Flags
             * ----------------------------------------*/
            if (method_exists($topic, 'flags')) {
                $topic->flags()->delete();
            }

            /** -----------------------------------------
             * Delete the Topic Itself
             * ----------------------------------------*/
            $topic->delete();

            DB::commit();

            Log::info('Forum topic deleted successfully for topic ID: ' . $topic->id);

            return ApiResponse::success(
                null,
                $this->translationService->getTranslationForApiResponse(
                    'topic_delete_success',
                    'messages'
                )
            );
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Forum topic deletion failed', [
                'topic_id' => $topic->id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'something_went_wrong',
                    'messages'
                ),
                500
            );
        }
    }

    private function deleteFromS3UsingUrl(?string $url): void
    {
        if (empty($url)) {
            return;
        }

        try {
            $parsed = parse_url($url);

            if (!isset($parsed['path'])) {
                return;
            }

            // Remove leading slash
            $key = ltrim($parsed['path'], '/');

            $this->storage->delete($key);
        } catch (\Throwable $e) {
            Log::warning('S3 deletion failed using URL for URL: ' . $url, [
                'error' => $e->getMessage(),
            ]);
        }
    }


    public function uploadImage(Request $request)
    {
        try {
            $data = $request->validate([
                'image' => 'required|image|max:5120',
            ]);
            $key = $this->storage->putFile('forum/images', $request->file('image'));

            return ApiResponse::success([
                'url' => $this->storage->publicUrl($key)
            ]);
        } catch (\Exception $e) {
            Log::error('Forum image upload failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Image upload failed', 500);
        }
    }


    public function index(Request $request)
    {
        try {
            $locale = app()->getLocale();

            // Dropdown Mode (Lightweight)
            if ($request->boolean('dropdown')) {
                $topics = ForumTopic::approved()
                    ->forLocale($locale)
                    ->when($request->search, function ($q) use ($request) {
                        $q->where('title', 'like', '%' . $request->search . '%');
                    })
                    ->select('id', 'title')
                    ->orderBy('title', 'asc')
                    ->get()
                    ->map(function ($topic) {
                        return [
                            'id' => $topic->id,
                            'title' => $topic->title ?? 'Untitled',
                        ];
                    });

                return ApiResponse::success(
                    $topics,
                    $this->translationService->getTranslationForApiResponse('forum_topics_dropdown_fetched', 'messages')
                );
            }

            Log::info('Fetching forum topics', ['locale' => $locale]);

            $topics = ForumTopic::approved()
                ->forLocale($locale)
                ->with([
                    'author.badges',
                    'votes:id,user_id,vote,votable_id',
                    'images'
                ])
                // ->orderByRaw(
                //     '(CAST(upvote_count AS SIGNED) - CAST(downvote_count AS SIGNED)) DESC'
                // )
                ->orderByDesc('created_at')
                ->paginate($request->get('per_page', 20));

            return ForumTopicListResource::collection($topics);
        } catch (\Exception $e) {
            Log::error('Fetch forum topics failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('unable_to_fetch_forum_topics', 'messages'),
                500
            );
        }
    }

    public function show(string $slug, Request $request)
    {
        try {
            $locale = app()->getLocale();
            $visitorId = $request->header('X-Visitor-Id');
            $user = auth('sanctum')->user();
            $userId = $user?->id;

            Log::info('Fetching forum topic for locale: ' . $locale . ' and slug: ' . $slug);

            $topic = ForumTopic::approved()
                ->forLocale($locale)
                ->where('slug', $slug)
                ->with([
                    'author:id,name,email,avatar',
                    'author.badges',
                    'images',
                    'comments' => fn($q) =>
                    $q->where('is_hidden', false)
                        ->latest()
                        ->with(['author:id,name,email,avatar', 'author.badges'])
                ])
                ->firstOrFail();

            $ads = [
                'banners' => [
                    'top' => $this->adResolver->resolveForForumTopic(
                        $topic->id,
                        'banner',
                        $userId,
                        $visitorId,
                        'page_load',
                        'top'
                    ),
                    'middle' => $this->adResolver->resolveForForumTopic(
                        $topic->id,
                        'banner',
                        $userId,
                        $visitorId,
                        'page_load',
                        'middle'
                    ),
                    'bottom' => $this->adResolver->resolveForForumTopic(
                        $topic->id,
                        'banner',
                        $userId,
                        $visitorId,
                        'page_load',
                        'bottom'
                    ),
                    'side' => $this->adResolver->resolveForForumTopic(
                        $topic->id,
                        'banner',
                        $userId,
                        $visitorId,
                        'page_load',
                        'side'
                    ),
                ],
            ];

            return ApiResponse::success([
                'topic' => new ForumTopicShowResource($topic),
                'ads'   => $ads,
            ]);
        } catch (ModelNotFoundException) {
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('topic_not_found', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            Log::error('Fetch forum topic failed', ['error' => $e->getMessage()]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('unable_to_fetch_forum_topic', 'messages'),
                500
            );
        }
    }


    public function myTopics(Request $request)
    {
        try {
            $userId = $request->query('user_id') ?? $request->user('sanctum')->id;
            $locale = app()->getLocale();

            Log::info('Fetching user forum topics for user ID: ' . $userId . ' and locale: ' . $locale);

            $data = $request->validate([
                'status'   => 'nullable|in:draft,pending,approved,rejected',
                'per_page' => 'nullable|integer|min:1|max:100',
            ]);

            $topics = ForumTopic::query()
                ->where('user_id', $userId)
                ->forLocale($locale)
                ->when(
                    $data['status'] ?? null,
                    fn($q, $status) => $q->where('status', $status)
                )
                ->with([
                    'author.badges',
                    'votes:id,user_id,vote,votable_id',
                    'images',
                    'flags',
                    'tags'
                ])
                ->orderByRaw(
                    '(CAST(upvote_count AS SIGNED) - CAST(downvote_count AS SIGNED)) DESC'
                )
                ->paginate($data['per_page'] ?? 20);

            return ForumTopicListResource::collection($topics);
        } catch (\Exception $e) {
            Log::error('Fetch user forum topics failed', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'unable_to_fetch_forum_topics',
                    'messages'
                ),
                500
            );
        }
    }

    public function relatedTopics(string $topicId)
    {
        try {
            $locale = app()->getLocale();

            Log::info(
                'Fetching related forum topics using weighted tag matching for topic ID: ' .
                    $topicId . ' and locale: ' . $locale
            );

            $topic = ForumTopic::findOrFail($topicId);

            $relatedTopics = $this->relatedTopicService->getRelatedTopics(
                $topic,
                $locale
            );

            Log::info(
                'Successfully fetched ' . $relatedTopics->count() .
                    ' related forum topics using weighted tag matching for topic ID: ' . $topicId
            );

            return ForumTopicListResource::collection($relatedTopics);
        } catch (ModelNotFoundException) {
            Log::warning(
                'Related forum topics fetch failed because topic was not found. Topic ID: ' . $topicId
            );

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'topic_not_found',
                    'messages'
                ),
                404
            );
        } catch (\Exception $e) {
            Log::error(
                'Fetch related forum topics failed for topic ID: ' . $topicId .
                    ' with error: ' . $e->getMessage()
            );

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'unable_to_fetch_related_forum_topics',
                    'messages'
                ),
                500
            );
        }
    }
}
