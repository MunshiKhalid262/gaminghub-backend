<?php

namespace App\Http\Controllers\API\Author;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Game;
use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Models\GameFeature;
use App\Models\GameImage;
use App\Models\GameSocial;
use App\Models\Platform;
use App\Services\BulkImportService;
use App\Services\ModuleTranslationService;
use App\Services\Storage\S3StorageService;
use App\Services\TagService;
use App\Services\TranslationService;
use App\Services\ImageService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GameController extends Controller
{
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected TranslationService $translationService;
    protected BulkImportService $bulkImportService;
    protected ModuleTranslationService $moduleTranslationService;
    protected ImageService $imageService;

    public function __construct(
        S3StorageService $storage,
        TagService $tagService,
        TranslationService $translationService,
        BulkImportService $bulkImportService,
        ModuleTranslationService $moduleTranslationService,
        ImageService $imageService
    ) {
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->translationService = $translationService;
        $this->bulkImportService = $bulkImportService;
        $this->moduleTranslationService = $moduleTranslationService;
        $this->imageService = $imageService;
    }

    public function index(Request $request)
    {
        try {
            $request->validate([
                'per_page'   => 'sometimes|integer|min:1|max:100',
                'page'       => 'sometimes|integer|min:1',
                'search'     => 'sometimes|string|max:255',
                'status_id'  => 'sometimes|uuid|exists:statuses,id',
                'genre_id'   => 'sometimes|uuid|exists:genres,id',
                'network_id' => 'sometimes|uuid|exists:networks,id',
                'dropdown'   => 'sometimes|boolean',
                'all'        => 'sometimes|boolean',
            ]);

            $authorId = $request->user('sanctum')->id;

            // Dropdown Mode (Author only sees own games)
            if ($request->boolean('dropdown')) {
                $games = Game::with('translations')
                    ->select('id', 'title')
                    ->orderBy('title', 'asc')
                    ->get()
                    ->each
                    ->applyTranslations();

                return ApiResponse::success(
                    $games,
                    $this->translationService->getTranslationForApiResponse('games_dropdown_fetched', 'messages')
                );
            }

            $query = Game::with([
                'translations',
                'features.translations',
                'images.translations',
                'genres.translations',
                'networks.translations',
                'platforms.translations',
                'socials.translations',
                'status.translations',
                'tags'
            ])
                ->where('created_by', $authorId); // 🔐 Ownership restriction

            // Apply existing filters
            $this->applyFilters($query, $request);

            if ($request->boolean('all')) {
                $games = $query->orderByDesc('created_at')->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page    = (int) $request->get('page', 1);

                $games = $query->orderByDesc('created_at')
                    ->paginate($perPage, ['*'], 'page', $page);
            }

            $collection = $games instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $games->getCollection()
                : $games;

            $collection->each(function ($game) {
                foreach ($game->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                $this->applyGameTranslations($game);
            });

            return ApiResponse::success(
                $games,
                $this->translationService->getTranslationForApiResponse('game_fetch_success', 'messages')
            );
        } catch (\Exception $e) {
            Log::error('Author Game List Error: ' . $e->getMessage());

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    /**
     * Show Author's Own Game
     */
    public function show($id, Request $request)
    {
        try {
            $user = $request->user('sanctum');

            $game = Game::query()
                ->where('created_by', $user->id) // only author games
                ->with([
                    'translations',
                    'features.translations',
                    'images.translations',
                    'genres.translations',
                    'networks.translations',
                    'platforms.translations',
                    'socials.translations',
                    'tags'
                ])
                ->findOrFail($id);

            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());

            foreach ($game->images as $image) {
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
                $game,
                $this->translationService->getTranslationForApiResponse('game_details_success', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('game_not_found', 'messages'),
                404
            );
        }
    }

    /**
     * Apply filters to the query
     */
    private function applyFilters($query, Request $request)
    {
        if ($request->filled('search')) {
            TranslationHelper::applySearch($query, $request->get('search'), ['title', 'description']);
        }

        if ($request->filled('status_id')) {
            $query->where('status_id', $request->get('status_id'));
        }

        if ($request->filled('genre_id')) {
            $query->whereHas('genres', fn($q) => $q->where('genres.id', $request->get('genre_id')));
        }

        if ($request->filled('network_id')) {
            $query->whereHas('networks', fn($q) => $q->where('networks.id', $request->get('network_id')));
        }
    }

    /**
     * Apply translations to game and its relations
     */
    private function applyGameTranslations($game)
    {
        $game->applyTranslations();
        $relations = ['features', 'images', 'genres', 'networks', 'platforms', 'socials'];

        foreach ($relations as $relation) {
            $game->$relation?->each->applyTranslations();
        }

        $game->status?->applyTranslations();
    }

    /**
     * Generate presigned URL for image
     */
    private function generatePresignedUrl(?string $path): ?string
    {
        if (!$path)
            return null;
        try {
            return $this->storage->presignedDownloadUrl($path, config('app.aws_temp_url_expires'));
        } catch (\Throwable) {
            return null;
        }
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:games,title',
                'tagline' => 'required|string',
                'description' => 'required|string',
                'status_id' => 'required|uuid|exists:statuses,id',
                'release_date' => 'required|date',
                'developer' => 'nullable|string',
                'download_link' => 'required|string',
                'website_link' => 'nullable|string',
                'age_rating' => 'nullable|string|max:20',
                'in_app_purchases' => 'nullable|string|max:50',
                'size' => 'nullable|string|max:50',
                'features' => 'nullable|array',
                'images' => 'required|array',
                'images.*' => 'image|max:5120',
                'genres' => 'required|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'platforms' => 'nullable|array',
                'socials' => 'nullable|array',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                'tags' => 'required|array',
                'tags.*' => 'string|max:10',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
            ]);

            $authorId = $request->user('sanctum')->id; // 🔐 Force author ownership

            // Create Game
            $game = Game::create([
                'title' => $data['title'],
                'tagline' => $data['tagline'],
                'description' => $data['description'],
                'release_date' => $data['release_date'],
                'status_id' => $data['status_id'],
                'download_link' => $data['download_link'],
                'developer' => $data['developer'] ?? null,
                'website_link' => $data['website_link'] ?? null,
                'created_by' => $authorId,
            ]);

            // Tags
            if (!empty($data['tags'])) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            // Features
            if (!empty($data['features'])) {
                foreach ($data['features'] as $feature) {
                    GameFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'],
                    ]);
                }
            }

            // Images (S3 upload & Optimize)
            if ($request->has('images')) {
                foreach ($request->images as $imageData) {
                    if (isset($imageData['file']) && $imageData['file'] instanceof \Illuminate\Http\UploadedFile) {

                        $file = $imageData['file'];

                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file');
                        }

                        // Optimize
                        $optimizedContent = $this->imageService->optimize(
                            $file,
                            config('media.games.width', 800),
                            config('media.games.height', 450),
                            config('media.games.quality', 80)
                        );

                        // Upload
                        $path = 'games/' . Str::uuid() . '.webp';
                        $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                            'ContentType' => 'image/webp'
                        ]);

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload game image to S3");
                        }

                        // Save to DB
                        GameImage::create([
                            'game_id' => $game->id,
                            'image_path' => $path,
                            'is_primary' => !empty($imageData['is_primary']),
                        ]);
                    }
                }
            }

            // Genres
            if (!empty($data['genres'])) {
                $game->genres()->attach($data['genres']);
            }

            // Networks
            if (!empty($data['networks'])) {
                $game->networks()->attach($data['networks']);
            }

            // Platforms
            if (!empty($data['platforms'])) {
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }

            // Socials
            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            // Auto-translation
            if (!empty($data['translate_locales'])) {
                $this->syncGameTranslations($game, $data['translate_locales'], null);
            }

            // Reload Relations
            $game->load([
                'features.translations',
                'images.translations',
                'genres.translations',
                'networks.translations',
                'platforms.translations',
                'socials.translations',
                'tags'
            ]);

            // Presigned URLs
            foreach ($game->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());

            DB::commit();

            return ApiResponse::success(
                $game,
                $this->translationService->getTranslationForApiResponse('game_create_success', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Author Add Game Error: ' . $e->getMessage());

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * Auto-translation: sync translatable fields to selected locales (same pattern as Tournament).
     * Uses config/translatable.php: Game (title, tagline, description), GameFeature (title, description), GameSocial (name).
     *
     * @param Game $game
     * @param array<string> $targetLocales From request translate_locales; 'en' is auto-included.
     * @param array{title?: string, tagline?: string, description?: string}|null $originalBaseFields For update; null = create.
     */
    private function syncGameTranslations(Game $game, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $game->load(['features.translations', 'socials.translations']);

        // 1. Game base – title, tagline, description (config translatable)
        $baseFields = array_filter([
            'title' => $game->getOriginal('title') ?? $game->title ?? '',
            'tagline' => $game->getOriginal('tagline') ?? $game->tagline ?? '',
            'description' => $game->getOriginal('description') ?? $game->description ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (!empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $game,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => true, 'context' => 'game']
            );
        }

        // 2. GameFeature – title, description (LAN page / config)
        foreach ($game->features ?? [] as $feature) {
            $title = $feature->getOriginal('title') ?? $feature->title ?? '';
            $description = $feature->getOriginal('description') ?? $feature->description ?? '';
            if ($title !== '' || $description !== '') {
                $fields = array_filter(['title' => $title, 'description' => $description], fn($v) => $v !== null && $v !== '');
                if (!empty($fields)) {
                    $this->moduleTranslationService->syncTranslations(
                        $feature,
                        $fields,
                        $targetLocales,
                        null,
                        ['preserve_html' => false, 'context' => 'game']
                    );
                }
            }
        }

        // 3. GameSocial – name (config)
        foreach ($game->socials ?? [] as $social) {
            $name = $social->getOriginal('name') ?? $social->name ?? '';
            if ($name !== '') {
                $this->moduleTranslationService->syncTranslations(
                    $social,
                    ['name' => $name],
                    $targetLocales,
                    null,
                    ['preserve_html' => false, 'context' => 'game']
                );
            }
        }
    }

    public function update(Request $request, Game $game)
    {
        try {
            // Ownership Check
            if ($game->created_by !== $request->user('sanctum')->id) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized_action', 'messages'),
                    403
                );
            }

            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:games,title,' . $game->id,
                'tagline' => 'required|string',
                'description' => 'required|string',
                'status_id' => 'required|uuid|exists:statuses,id',
                'release_date' => 'required|date',
                'developer' => 'nullable|string',
                'download_link' => 'required|string',
                'website_link' => 'nullable|string',
                'age_rating' => 'nullable|string|max:20',
                'in_app_purchases' => 'nullable|string|max:50',
                'size' => 'nullable|string|max:50',
                'features' => 'nullable|array',
                'images' => 'nullable|array',
                'images.*' => 'image|max:5120',
                'genres' => 'nullable|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'platforms' => 'nullable|array',
                'socials' => 'nullable|array',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                'tags' => 'required|array',
                'tags.*' => 'string|max:10',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
            ]);

            // Basic fields update
            $game->update([
                'title' => $data['title'],
                'tagline' => $data['tagline'],
                'description' => $data['description'],
                'release_date' => $data['release_date'],
                'status_id' => $data['status_id'],
                'download_link' => $data['download_link'],
                'developer' => $data['developer'] ?? null,
                'website_link' => $data['website_link'] ?? null,
                'age_rating' => $data['age_rating'] ?? null,
                'in_app_purchases' => $data['in_app_purchases'] ?? null,
                'size' => $data['size'] ?? null,
            ]);

            // Tags
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            // Features
            if (isset($data['features'])) {
                $game->features()->delete();
                foreach ($data['features'] as $feature) {
                    GameFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'],
                    ]);
                }
            }

            // Images
            if (isset($data['images'])) {
                $incomingIds = collect($data['images'])->pluck('id')->filter()->toArray();

                $imagesToDelete = $game->images()
                    ->whereNotIn('id', $incomingIds)
                    ->get();

                foreach ($imagesToDelete as $img) {
                    $this->storage->delete($img->image_path);
                    $img->delete();
                }

                // Process incoming images
                foreach ($data['images'] as $imgData) {

                    // 1. Update existing image
                    if (!empty($imgData['id'])) {
                        $game->images()->where('id', $imgData['id'])
                            ->update(['is_primary' => $imgData['is_primary']]);
                    }
                    // 2. Add and optimize new image
                    elseif (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {

                        $file = $imgData['file'];

                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file');
                        }

                        // Optimize
                        $optimizedContent = $this->imageService->optimize(
                            $file,
                            config('media.games.width', 800),
                            config('media.games.height', 450),
                            config('media.games.quality', 80)
                        );

                        // Upload
                        $path = 'games/' . Str::uuid() . '.webp';
                        $uploadSuccess = $this->storage->put($path, $optimizedContent, [
                            'ContentType' => 'image/webp'
                        ]);

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload game image to S3");
                        }

                        // Save to DB
                        $game->images()->create([
                            'id' => (string) Str::uuid(),
                            'image_path' => $path,
                            'is_primary' => $imgData['is_primary'] ?? false,
                        ]);
                    }
                }
            }

            // Genres
            if (isset($data['genres'])) {
                $game->genres()->sync($data['genres']);
            }

            // Networks
            if (isset($data['networks'])) {
                $game->networks()->sync($data['networks']);
            }

            // Platforms
            if (isset($data['platforms'])) {
                $game->platforms()->detach();
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }

            // Socials
            if (isset($data['socials'])) {
                $game->socials()->delete();
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            // Update literals
            TranslationHelper::updateLiteralsFromConfig($game, $request);

            // Auto-translation
            if (!empty($data['translate_locales'])) {
                $this->syncGameTranslations($game, $data['translate_locales'], null);
            }

            DB::commit();

            // Reload relations
            $game->load([
                'features.translations',
                'images.translations',
                'genres.translations',
                'networks.translations',
                'platforms.translations',
                'socials.translations',
                'tags'
            ]);

            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());

            foreach ($game->images as $image) {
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
                $game,
                $this->translationService->getTranslationForApiResponse('game_update_success', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Author Update Game Error: ' . $e->getMessage());

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * Delete all translations for the given game: the game itself and related translatable models
     * (GameFeature, GameImage, GameSocial, Platform). Uses ModuleTranslationService::deleteForReference.
     */
    public function deleteTranslations(Game $game, Request $request)
    {
        try {
            // Ownership Check
            if ($game->created_by !== $request->user('sanctum')->id) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized_action', 'messages'),
                    403
                );
            }
            $totalDeleted = 0;

            // 1. Game's own translation
            $totalDeleted += $this->moduleTranslationService->deleteForReference(Game::class, $game->getKey());

            // 2. GameFeature translations (game->features)
            $game->loadMissing('features');
            foreach ($game->features as $feature) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameFeature::class, $feature->getKey());
            }

            // 3. GameImage translations (game->images)
            $game->loadMissing('images');
            foreach ($game->images as $image) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameImage::class, $image->getKey());
            }

            // 4. GameSocial translations (game->socials)
            $game->loadMissing('socials');
            foreach ($game->socials as $social) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameSocial::class, $social->getKey());
            }

            // 5. Platform translations (game->platforms)
            $game->loadMissing('platforms');
            foreach ($game->platforms as $platform) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(Platform::class, $platform->getKey());
            }

            return ApiResponse::success(
                ['deleted' => $totalDeleted],
                $this->translationService->getTranslationForApiResponse('game_translations_deleted', 'messages')
                    ?? 'Game translations deleted successfully'
            );
        } catch (\Exception $e) {
            Log::error('Delete game translations error: ' . $e->getMessage(), ['game_id' => $game->getKey()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Remove all translations for a single locale for the given game (game + features, images, socials, platforms).
     * Does not delete translation rows; removes only the given locale from literals.
     */
    public function deleteTranslationsForLocale(Game $game, string $locale, Request $request)
    {
        try {
            // Ownership Check
            if ($game->created_by !== $request->user('sanctum')->id) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized_action', 'messages'),
                    403
                );
            }
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error('Invalid locale.', 422);
            }

            $updated = 0;

            if ($this->moduleTranslationService->removeLocaleForReference(Game::class, $game->getKey(), $locale)) {
                $updated++;
            }

            $game->loadMissing(['features', 'images', 'socials', 'platforms']);

            foreach ($game->features as $feature) {
                if ($this->moduleTranslationService->removeLocaleForReference(GameFeature::class, $feature->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($game->images as $image) {
                if ($this->moduleTranslationService->removeLocaleForReference(GameImage::class, $image->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($game->socials as $social) {
                if ($this->moduleTranslationService->removeLocaleForReference(GameSocial::class, $social->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($game->platforms as $platform) {
                if ($this->moduleTranslationService->removeLocaleForReference(Platform::class, $platform->getKey(), $locale)) {
                    $updated++;
                }
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                $this->translationService->getTranslationForApiResponse('game_translations_locale_removed', 'messages')
                    ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error('Delete game translations for locale error: ' . $e->getMessage(), [
                'game_id' => $game->getKey(),
                'locale' => $locale ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Game $game, Request $request)
    {
        try {
            // Ownership Check
            if ($game->created_by !== $request->user('sanctum')->id) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized_action', 'messages'),
                    403
                );
            }

            DB::beginTransaction();

            // Delete images from S3 and DB
            foreach ($game->images as $img) {
                try {
                    $this->storage->delete($img->image_path);
                } catch (\Throwable $e) {
                    Log::warning("Failed to delete image from S3: {$img->image_path}");
                }
            }
            $game->images()->delete();

            // Delete related features and socials
            $game->features()->delete();
            $game->socials()->delete();

            // Detach relationships (genres, networks, platforms)
            $game->genres()->detach();
            $game->networks()->detach();
            $game->platforms()->detach();

            // Delete game itself
            $game->delete();

            DB::commit();

            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('game_delete_success', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        try {
            // Ownership Check
            $game = Game::findOrFail($id);
            if ($game->created_by !== $request->user('sanctum')->id) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized_action', 'messages'),
                    403
                );
            }
            DB::beginTransaction();

            $lang = App::getLocale();

            $data = $request->validate([
                'title' => 'sometimes|string|max:255',
                'tagline' => 'sometimes|string',
                'description' => 'sometimes|string',
                'features' => 'nullable|array',
                'features.*.id' => 'required|uuid|exists:game_features,id',
                'features.*.title' => 'required|string',
                'features.*.description' => 'nullable|string',
                'images' => 'nullable|array',
                'images.*.id' => 'required|uuid|exists:game_images,id',
                'images.*.file' => 'required|image',
                'socials' => 'nullable|array',
                'socials.*.id' => 'required|uuid|exists:game_socials,id',
                'socials.*.name' => 'required|string',
            ]);

            // ----------------------
            // Update Game translations
            // ----------------------
            $gameFields = array_intersect_key($data, array_flip(['title', 'tagline', 'description']));
            if (!empty($gameFields)) {
                $translation = $game->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$lang] = array_merge($literals[$lang] ?? [], $gameFields);
                $translation->update(['literals' => $literals]);

                Log::debug('[GameTranslation][UPDATE] Game translations updated', [
                    'id' => $game->id,
                    'language' => $lang,
                    'fields' => $gameFields,
                    'literals' => $literals
                ]);
            }

            // ----------------------
            // Update Feature translations
            // ----------------------
            if (!empty($data['features'])) {
                foreach ($data['features'] as $featureData) {
                    $feature = GameFeature::findOrFail($featureData['id']);
                    $featureTranslation = $feature->translations()->firstOrCreate([], ['literals' => []]);
                    $featureLiterals = $featureTranslation->literals ?? [];
                    $featureLiterals[$lang] = array_merge($featureLiterals[$lang] ?? [], [
                        'title' => $featureData['title'],
                        'description' => $featureData['description'],
                    ]);
                    $featureTranslation->update(['literals' => $featureLiterals]);

                    Log::debug('[GameTranslation][UPDATE] Feature translation updated', [
                        'feature_id' => $feature->id,
                        'language' => $lang,
                        'title' => $featureData['title'],
                        'description' => $featureData['description'],
                    ]);
                }
            }

            // ----------------------
            // Update Image translations
            // ----------------------
            if (isset($data['images'])) {
                foreach ($data['images'] as $imgData) {
                    if (!empty($imgData['id'])) {
                        // Existing image: update translation
                        $image = GameImage::findOrFail($imgData['id']);
                        $imageTranslation = $image->translations()->firstOrCreate([], ['literals' => []]);
                        $literals = $imageTranslation->literals ?? [];

                        // Use uploaded file if provided, otherwise fallback to "en"
                        if (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {
                            Log::debug('[GameTranslation][UPDATE] New Image update for: ', [
                                'image_id' => $image->id
                            ]);
                            $path = $this->storage->putFile('games', $imgData['file']);
                            $literals[$lang] = ['image_path' => $path];
                        } else {
                            Log::debug('[GameTranslation][UPDATE] Existing Image for: ', [
                                'image_id' => $image->id
                            ]);
                            $literals[$lang] = ['image_path' => $image->getTranslatedValue('image_path', 'en')];
                        }

                        $imageTranslation->update(['literals' => $literals]);
                    }
                }
            }


            // ----------------------
            // Update Social translations
            // ----------------------
            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $socialData) {
                    $social = GameSocial::findOrFail($socialData['id']);
                    $socialTranslation = $social->translations()->firstOrCreate([], ['literals' => []]);
                    $socialLiterals = $socialTranslation->literals ?? [];
                    $socialLiterals[$lang] = array_merge($socialLiterals[$lang] ?? [], [
                        'name' => $socialData['name'],
                    ]);
                    $socialTranslation->update(['literals' => $socialLiterals]);

                    Log::debug('[GameTranslation][UPDATE] Social translation updated', [
                        'social_id' => $social->id,
                        'language' => $lang,
                        'name' => $socialData['name']
                    ]);
                }
            }

            // Reload with relations
            $game->load([
                'translations',
                'features.translations',
                'images.translations',
                'socials.translations'
            ]);

            DB::commit();

            $game = TranslationHelper::applyToModels($game);


            // Add presigned URLs for images
            foreach ($game->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Game translation update error: ' . $e->getMessage(), [
                'game_id' => $id,
                'request' => $request->all()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }
}
