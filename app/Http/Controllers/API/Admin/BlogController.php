<?php

namespace App\Http\Controllers\API\Admin;

use App\Constants\Role;
use App\Events\NotifyBlogApproved;
use App\Events\NotifyBlogRejected;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{Blog, BlogImage, BlogCategory};
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\Storage\S3StorageService;
use Illuminate\Support\Str;
use App\Services\{TagService, TranslationService, BlogTranslationService, ImageService};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\App;
use App\Services\Achievements\AchievementUnlockService;

class BlogController extends Controller
{
    protected TagService $tagService;
    protected TranslationService $translationService;
    protected S3StorageService $storage;
    protected BlogTranslationService $blogTranslationService;
    protected ImageService $imageService;
    protected AchievementUnlockService $achievementUnlockService;

    public function __construct(TagService $tagService, TranslationService $translationService, S3StorageService $storage, BlogTranslationService $blogTranslationService, ImageService $imageService, AchievementUnlockService $achievementUnlockService)
    {
        $this->tagService = $tagService;
        $this->translationService = $translationService;
        $this->storage = $storage;
        $this->blogTranslationService = $blogTranslationService;
        $this->imageService = $imageService;
        $this->achievementUnlockService = $achievementUnlockService;
    }

    public function store(Request $request)
    {
        Log::info('Creating new blog post started...');
        try {
            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:blogs,title',
                'summary' => 'nullable|string',
                'content' => 'required|string',
                'status' => 'required|in:draft,published,archived,pending',
                'author_id' => 'required|string|max:255|exists:users,id',
                'is_published' => 'nullable|boolean',
                'published_at' => 'nullable|date',

                // Images
                'images' => 'required|array',
                'images.*.file' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120', // Max 5MB
                'images.*.is_primary' => 'nullable|boolean',

                // publish_languages
                'publish_languages' => 'nullable|array',
                'publish_languages.*' => 'string',

                // Tags (plain strings)
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:25',

                // Category and Game
                'category_id' => 'nullable|uuid|exists:blog_categories,id',
                'game_id' => 'nullable|uuid|exists:games,id',
            ]);
            if ($data['status'] === 'published' && empty($data['publish_languages'])) {
                return ApiResponse::error("Languages are required when publishing a blog", 422);
            }
            Log::info('Validated blog request data: ');
            $user = $request->user('sanctum');
            $user->loadMissing('roles');
            if ($user && $user->hasRole(Role::AUTHOR) && $data['status'] === 'published') {
                $status = 'pending';
                $data['status'] = $status;
                Log::info('Author role detected. Setting blog status to pending for review.');
            }
            // Create Blog
            $blog = Blog::create([
                'title' => $data['title'],
                'slug' => Str::slug($data['title']),
                'summary' => $data['summary'] ?? null,
                'content' => $data['content'],
                'status' => $data['status'],
                'is_published' => $data['is_published'] ?? false,
                'published_at' => $data['published_at'] ?? null,
                'publish_languages' => $data['publish_languages'] ?? [],
                'created_by' => $data['author_id'] ?? $user->id ?? null,
                'assigned_by' => $user ? $user->id : null,
                'category_id' => $data['category_id'] ?? null,
                'game_id' => $data['game_id'] ?? null,

            ]);

            $this->blogTranslationService->handleAutoTranslations(
                $blog,
                $data['publish_languages'] ?? []
            );

            // Sync Tags (if provided)
            if (!empty($data['tags'])) {
                $this->tagService->syncTags($blog, $data['tags']);
            }

            // Upload Blog Images (S3 & Optimize)
            foreach ($data['images'] as $img) {
                if (isset($img['file']) && $img['file'] instanceof \Illuminate\Http\UploadedFile) {
                    $file = $img['file'];

                    if (!str_starts_with($file->getMimeType(), 'image/')) {
                        throw new \Exception('Invalid image file for blog');
                    }

                    // Optimize Image
                    $optimizedContent = $this->imageService->optimize(
                        $file,
                        config('media.blogs.width', 1200),
                        config('media.blogs.height', 630),
                        config('media.blogs.quality', 80)
                    );

                    $path = 'blogs/' . Str::uuid() . '.webp';

                    // Upload explicitly without public visibility (letting CloudFront handle it)
                    $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                        'ContentType' => 'image/webp'
                    ]);

                    if (!$uploadSuccess) {
                        throw new \Exception("Failed to upload blog image to S3");
                    }

                    BlogImage::create([
                        'blog_id' => $blog->id,
                        'image_path' => $path,
                        'is_primary' => !empty($img['is_primary']),
                    ]);
                }
            }

            // Reload blog with images & tags
            $blog->load(['images', 'tags']);

            // Add presigned URLs
            foreach ($blog->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            DB::commit();
            Log::info('Blog post created successfully with ID: ' . $blog->id);
            return ApiResponse::success($blog, $this->translationService->getTranslationForApiResponse('blog_create_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create Blog Error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $blog = Blog::query()->visibleTo($request->user('sanctum'))->findOrFail($id);
            $originalFields = [
                'title' => $blog->title,
                'summary' => $blog->summary,
                'content' => $blog->content,
            ];

            $data = $request->validate([
                'title' => "required|string|max:255|unique:blogs,title,{$blog->id}",
                'summary' => 'nullable|string',
                'content' => 'required|string',
                'status' => 'required|in:draft,published,archived',
                'author_id' => 'nullable|string|max:255|exists:users,id',
                'is_published' => 'nullable|boolean',
                'published_at' => 'nullable|date',

                // Optional Images Update
                'images' => 'nullable|array',
                'images.*.id' => 'nullable|string|exists:blog_images,id',
                'images.*.file' => 'nullable|file|mimes:jpg,jpeg,png,webp',
                'images.*.is_primary' => 'nullable|boolean',

                // publish_languages
                'publish_languages' => 'nullable|array',
                'publish_languages.*' => 'string',

                // Update Tags
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:25',
                'category_id' => 'nullable|uuid|exists:blog_categories,id',
                'game_id' => 'nullable|uuid|exists:games,id',
            ]);

            if ($data['status'] === 'published' && empty($data['publish_languages'])) {
                return ApiResponse::error("Languages are required when publishing a blog", 422);
            }

            $user = $request->user('sanctum');
            $user->loadMissing('roles');
            if ($user && $user->hasRole(Role::AUTHOR) && $data['status'] === 'published') {
                $status = 'pending';
                $data['status'] = $status;
                Log::info('Author role detected. Setting blog status to pending for review.');
            }

            // Detect English change BEFORE update
            $updatedFields = [
                'title' => $data['title'],
                'summary' => $data['summary'] ?? null,
                'content' => $data['content'],
            ];

            $this->blogTranslationService->handleAutoTranslationsOnUpdate(
                $blog,
                $data['publish_languages'] ?? [],
                $originalFields,
                $updatedFields
            );

            // Update blog
            $blog->update([
                'title' => $data['title'],
                'slug' => Str::slug($data['title']),
                'summary' => $data['summary'] ?? null,
                'content' => $data['content'],
                'status' => $data['status'],
                'is_published' => $data['is_published'] ?? $blog->is_published,
                'published_at' => $data['published_at'] ?? $blog->published_at,
                'publish_languages' => $data['publish_languages'] ?? $blog->publish_languages,
                'updated_by' => $user ? $user->id : null,
                'category_id' => $data['category_id'] ?? $blog->category_id,
                'game_id' => $data['game_id'] ?? $blog->game_id,
                'created_by' => $data['author_id'] ?? $blog->created_by ?? null,
                'assigned_by' => $user ? $user->id : null,
            ]);

            $this->blogTranslationService->handleAutoTranslations(
                $blog,
                $data['publish_languages'] ?? []
            );

            TranslationHelper::updateLiteralsFromConfig($blog, $request);

            // Update tags
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($blog, $data['tags']);
            }

            if (isset($data['images'])) {
                $incomingIds = collect($data['images'])->pluck('id')->filter()->toArray();
                $imagesToDelete = $blog->images()->whereNotIn('id', $incomingIds)->get();

                foreach ($imagesToDelete as $img) {
                    $this->storage->delete($img->image_path);
                    $img->delete();
                }

                foreach ($data['images'] as $imgData) {
                    if (!empty($imgData['id'])) {
                        // Update primary flag for existing images
                        $blog->images()->where('id', $imgData['id'])
                            ->update(['is_primary' => $imgData['is_primary']]);
                    } elseif (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {
                        // Add and optimize new images
                        $file = $imgData['file'];

                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file for blog');
                        }

                        // Optimize Image
                        $optimizedContent = $this->imageService->optimize(
                            $file,
                            config('media.blogs.width', 1200),
                            config('media.blogs.height', 630),
                            config('media.blogs.quality', 80)
                        );

                        $path = 'blogs/' . Str::uuid() . '.webp';

                        $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                            'ContentType' => 'image/webp'
                        ]);

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload blog image to S3");
                        }

                        $blog->images()->create([
                            'id' => (string) Str::uuid(),
                            'image_path' => $path,
                            'is_primary' => $imgData['is_primary'] ?? false,
                        ]);
                    }
                }
            }

            // Reload with relations
            $blog->load(['images', 'tags']);

            // Presigned URLs
            foreach ($blog->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            DB::commit();

            if ($data['status'] === 'published') {
                // notify author about approval
                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'blog.approved',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $blog->created_by,
                    'data' => json_encode([
                        'message' => "Your article \"{$blog->title}\" has been approved and published!",
                        'blog' => $blog,
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                event(new NotifyBlogApproved($blog->created_by, $blog));
            }

            return ApiResponse::success($blog, $this->translationService->getTranslationForApiResponse('blog_update_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Update Blog Error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    /**
     * Dropdown list for blog categories (id + name).
     */
    public function blogCategoriesDropdown(Request $request)
    {
        try {
            $request->validate([
                'only_active' => 'sometimes|boolean',
            ]);

            $query = BlogCategory::query()->select('id', 'name')->orderBy('name');
            if ($request->boolean('only_active', true)) {
                $query->where('is_active', true);
            }

            $categories = $query->get();

            return ApiResponse::success($categories, 'Blog categories fetched successfully.');
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            Log::error('Blog categories dropdown failed', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    public function index(Request $request)
    {
        // Validate query parameters
        $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
            'search' => 'sometimes|string|max:255',
            'status' => 'sometimes|string|in:draft,published,archived,pending,rejected'
        ]);
        $blogs = Blog::query();

        $checkRole = $request->user('sanctum') ? $request->user('sanctum')->hasRole(Role::PUBLISHER) || $request->user('sanctum')->hasRole(Role::ADMIN) : false;
        if (!$checkRole) {
            // Non-publisher users can only see their own blogs
            $blogs->visibleTo($request->user('sanctum'));
        }

        $blogs = $blogs->with(['images' => function ($q) {
            $q->where('is_primary', true);
        }, 'tags', 'creator:id,name,email'])
            ->when($request->status, fn($q) => $q->where('status', $request->status))
            ->when($request->search, fn($q) => $q->where('title', 'LIKE', '%' . $request->search . '%'))
            ->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 10);

        // Attach presigned URL for primary image
        foreach ($blogs as $blog) {
            $primary = $blog->images->first();

            if ($primary) {
                try {
                    $primary->image_url = $this->storage->presignedDownloadUrl(
                        $primary->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $primary->image_url = null;
                }
            }
        }

        return ApiResponse::success($blogs, $this->translationService->getTranslationForApiResponse('blogs_fetched', 'messages'));
    }

    public function show($id)
    {
        $blog = Blog::query()->visibleTo(auth('sanctum')->user())->with(['translations', 'images', 'tags', 'creator:id,name,email'])->findOrFail($id);
        $blog->applyTranslations();

        foreach ($blog->images as $image) {
            try {
                $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
            } catch (\Throwable $e) {
                $image->image_url = null;
            }
        }

        return ApiResponse::success($blog, $this->translationService->getTranslationForApiResponse('blog_details_fetched', 'messages'));
    }

    public function destroy($id)
    {
        DB::beginTransaction();

        try {
            $blog = Blog::query()->visibleTo(auth('sanctum')->user())->with('images')->findOrFail($id);
            if (!$blog) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('blog_not_found', 'messages'), 404);
            }

            // Delete all images from S3
            foreach ($blog->images as $image) {
                if (!empty($image->image_path)) {
                    $this->storage->delete($image->image_path);
                }
            }

            // Delete image records
            $blog->images()->delete();

            // Remove all tag associations
            if (method_exists($blog, 'tags')) {
                $blog->tags()->sync([]);
            }

            // Delete blog
            $blog->delete();

            DB::commit();

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse('blog_deleted', 'messages')
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error('Blog Delete Error', ['error' => $e->getMessage()]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $lang = App::getLocale();

            // Validate incoming translation fields
            $data = $request->validate([
                'title'   => 'sometimes|string|max:255',
                'summary' => 'sometimes|string|max:500',
                'content' => 'sometimes|string'
            ]);

            $blog = Blog::query()->visibleTo(auth('sanctum')->user())->findOrFail($id);
            if (!$blog) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('blog_not_found', 'messages'), 404);
            }

            /*
        |--------------------------------------------------------------------------
        | Update Blog Translations (title, summary, content)
        |--------------------------------------------------------------------------
        */
            $blogFields = array_intersect_key($data, array_flip(['title', 'summary', 'content']));

            if (!empty($blogFields)) {
                $translation = $blog->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];

                $literals[$lang] = array_merge($literals[$lang] ?? [], $blogFields);

                $translation->update(['literals' => $literals]);

                Log::debug('[BlogTranslation][UPDATE] Blog translations updated', [
                    'id' => $blog->id,
                    'language' => $lang,
                    'fields' => $blogFields
                ]);
            }

            // Reload with translations
            $blog->load([
                'translations',
                'images'
            ]);

            DB::commit();

            // Apply translations to model response
            $blog = TranslationHelper::applyToModels($blog);

            // Add presigned URLs for images
            foreach ($blog->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            return ApiResponse::success(
                $blog,
                $this->translationService->getTranslationForApiResponse('blog_translations_updated', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Blog translation update error: ' . $e->getMessage(), [
                'blog_id' => $id,
                'request' => $request->all()
            ]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function toggleFeatured($id)
    {
        Log::info('Toggle featured blog started for ID: ' . $id);

        try {
            DB::beginTransaction();

            $blog = Blog::query()->visibleTo(auth('sanctum')->user())->findOrFail($id);
            if (!$blog) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('blog_not_found', 'messages'), 404);
            }

            // Only approved/published blog can be featured
            if ($blog->status !== 'published' || !$blog->is_published) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('only_published_blog_can_be_featured', 'messages'),
                    422
                );
            }

            if (!$blog->is_featured) {
                $featuredCount = Blog::where('is_featured', true)->count();
                if ($featuredCount >= 5) {
                    return ApiResponse::error($this->translationService->getTranslationForApiResponse('max_featured_blogs_error', 'message'), 422);
                }
            }

            $blog->is_featured = !$blog->is_featured;
            $blog->featured_at = $blog->is_featured ? now() : null;
            $blog->save();

            DB::commit();

            Log::info('Toggle featured blog completed for ID: ' . $id);

            return ApiResponse::success(
                $blog,
                $this->translationService->getTranslationForApiResponse('blog_feature_toggle_success', 'messages')
            );
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Toggle Featured Blog Error: ' . $e->getMessage());

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * Review a pending blog — approve or reject in a single endpoint
     * POST /admin/blogs/{id}/review
     *
     * Payload:
     *   action            required|in:approve,reject,unpublish
     *   publish_languages optional array (used on approve)
     *   rejection_note   nullable if action=reject
     */
    public function review(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Blog review started.", ['blog_id' => $id]);

        try {
            DB::beginTransaction();

            $blog = Blog::findOrFail($id);

            // Validate base + conditional rules in one pass
            $data = $request->validate([
                'action'         => 'required|in:approve,reject,unpublish',
                'rejection_note' => 'nullable|string|max:1000',
                'publish_languages' => 'sometimes|array',
                'publish_languages.*' => 'string',
            ]);

            $admin = $request->user('sanctum');

            if ($data['action'] === 'approve') {
                // Allow publishing from pending, rejected, archived, draft
                if (!in_array($blog->status, ['pending', 'rejected', 'archived', 'draft'], true)) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('blog_not_pending', 'messages'),
                        422
                    );
                }

                $blog->update([
                    'status'            => 'published',
                    'is_published'      => true,
                    'published_at'      => now(),
                    'rejection_note'    => null,
                    'rejected_by'       => null,
                    'rejected_at'       => null,
                    'updated_by'        => $admin->id,
                ]);

                $publishLanguages = $data['publish_languages'] ?? ($blog->publish_languages ?? []);
                $this->blogTranslationService->handleAutoTranslations($blog, $publishLanguages);

                // Unlock achievement for approved blog
                $achievements = $this->achievementUnlockService->onPost($blog->created_by, 'author');

                // notify author about approval
                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'blog.approved',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $blog->created_by,
                    'data' => json_encode([
                        'message' => "Your article \"{$blog->title}\" has been approved and published!",
                        'blog' => $blog,
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                event(new NotifyBlogApproved($blog->created_by, $blog));

                Log::info(__METHOD__ . "(" . __LINE__ . "): Blog approved.", ['blog_id' => $id]);

                $message = $this->translationService->getTranslationForApiResponse('blog_approved', 'messages');
            } elseif ($data['action'] === 'reject') {
                if (!$blog->isPending()) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('blog_not_pending', 'messages'),
                        422
                    );
                }

                $blog->update([
                    'status'         => 'rejected',
                    'is_published'   => false,
                    'rejection_note' => $data['rejection_note'] ?? null,
                    'rejected_by'    => $admin->id,
                    'rejected_at'    => now(),
                    'updated_by'     => $admin->id,
                ]);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Blog rejected.", [
                    'blog_id' => $id,
                    'note'    => $data['rejection_note'] ?? null,
                ]);

                // notify author about rejection
                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'blog.rejected',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $blog->created_by,
                    'data' => json_encode([
                        'message' => "Your article \"{$blog->title}\" has been rejected.",
                        'blog' => $blog,
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                event(new NotifyBlogRejected($blog->created_by, $blog));

                $message = $this->translationService->getTranslationForApiResponse('blog_rejected', 'messages');
            } else {
                // unpublish: allow published blogs to be taken down
                if ($blog->status !== 'published' || !$blog->is_published) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                        422
                    );
                }

                $blog->update([
                    'status'        => 'archived',
                    'is_published'  => false,
                    'updated_by'    => $admin->id,
                ]);

                Log::info(__METHOD__ . "(" . __LINE__ . "): Blog unpublished.", ['blog_id' => $id]);
                $message = 'Blog unpublished successfully.';
            }

            DB::commit();

            $blog->load(['images', 'tags', 'category']);

            return ApiResponse::success($blog, $message);
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Blog review failed.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }
}
