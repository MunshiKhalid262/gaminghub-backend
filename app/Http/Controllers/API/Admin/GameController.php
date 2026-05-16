<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Game, GameFeature, GameImage, GameSocial, Platform, Status};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Helpers\{ApiResponse, TranslationHelper};
use App\Services\{TranslationService, Storage\S3StorageService, TagService, BulkImportService, ModuleTranslationService};
use Illuminate\Support\Facades\{DB, Log, App};

class GameController extends Controller
{
    protected TranslationService $translationService;
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected BulkImportService $bulkImportService;
    protected ModuleTranslationService $moduleTranslationService;

    public function __construct(
        TranslationService $translationService,
        S3StorageService $storage,
        TagService $tagService,
        BulkImportService $bulkImportService,
        ModuleTranslationService $moduleTranslationService
    ) {
        $this->translationService = $translationService;
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->bulkImportService = $bulkImportService;
        $this->moduleTranslationService = $moduleTranslationService;
    }

    /**
     * Display a listing of all games for admin (no status filtering, no recommendations)
     */
    public function index(Request $request)
    {
        try {
            // Validate query parameters
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:statuses,id',
                'genre_id' => 'sometimes|uuid|exists:genres,id',
                'network_id' => 'sometimes|uuid|exists:networks,id',
                'dropdown' => 'sometimes|boolean',
                'all' => 'sometimes|boolean',
            ]);

            // If dropdown parameter is passed, return only id + title
            if ($request->boolean('dropdown')) {
                $games = Game::with('translations')->select('id', 'title')
                    ->orderBy('title', 'asc')
                    ->get()->each->applyTranslations();

                return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('games_dropdown_fetched', 'messages'));
            }

            $query = Game::with(['translations', 'features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'status.translations', 'tags']);

            // Apply filters
            $this->applyFilters($query, $request);

            // Admin view: simple pagination, no recommendations
            if ($request->boolean('all')) {
                $games = $query->orderByDesc('created_at')->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page = (int) $request->get('page', 1);

                $games = $query->orderByDesc('created_at')
                    ->paginate($perPage, ['*'], 'page', $page);
            }

            $collection = $games instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $games->getCollection()
                : $games;

            // Process each game
            $collection->each(function ($game) {
                foreach ($game->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                $this->applyGameTranslations($game);
            });

            return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('game_fetch_success', 'messages'));
        } catch (\Exception $e) {
            Log::error('Admin Game List Error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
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

    /**
     * Store a new game (admin).
     */
    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:games',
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

            $user = $request->user('sanctum') ?? null;

            $game = Game::create([
                'title' => $data['title'],
                'tagline' => $data['tagline'],
                'description' => $data['description'],
                'release_date' => $data['release_date'],
                'status_id' => $data['status_id'],
                'download_link' => $data['download_link'],
                'developer' => $data['developer'] ?? null,
                'website_link' => $data['website_link'] ?? null,
                'created_by' => $user?->id ?? null,
            ]);

            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            if (!empty($data['features'])) {
                foreach ($request->features as $feature) {
                    GameFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'],
                    ]);
                }
            }

            foreach ($request->images as $imageData) {
                if (isset($imageData['file']) && $imageData['file'] instanceof \Illuminate\Http\UploadedFile) {
                    $path = $this->storage->putFile('games', $imageData['file']);
                    GameImage::create([
                        'game_id' => $game->id,
                        'image_path' => $path,
                        'is_primary' => !empty($imageData['is_primary']),
                    ]);
                }
            }

            if (!empty($data['genres'])) {
                $game->genres()->attach($data['genres']);
            }
            if (!empty($data['networks'])) {
                $game->networks()->attach($data['networks']);
            }
            if (!empty($data['platforms'])) {
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }
            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncGameTranslations($game, $translateLocales, null);
            }

            $game->load(['features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'tags']);
            foreach ($game->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }
            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());
            DB::commit();
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_create_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin add game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Show a single game (admin – no status blocking).
     */
    public function show(Game $game, Request $request)
    {
        try {
            $game->load(['translations', 'features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'status.translations', 'tags']);
            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());
            foreach ($game->images as $image) {
                $image->image_url = $this->generatePresignedUrl($image->image_path);
            }
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_details_success', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            Log::error('Admin game details error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Update a game (admin).
     */
    public function update(Request $request, Game $game)
    {
        try {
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

            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            if (isset($data['features'])) {
                $game->features()->delete();
                foreach ($data['features'] as $feature) {
                    GameFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'],
                    ]);
                }
            } else {
                $game->features()->delete();
            }

            if (isset($data['images'])) {
                $incomingIds = collect($data['images'])->pluck('id')->filter()->toArray();
                $imagesToDelete = $game->images()->whereNotIn('id', $incomingIds)->get();
                foreach ($imagesToDelete as $img) {
                    try {
                        $this->storage->delete($img->image_path);
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete image from S3: {$img->image_path}");
                    }
                    $img->delete();
                }
                foreach ($data['images'] as $imgData) {
                    if (!empty($imgData['id'])) {
                        $game->images()->where('id', $imgData['id'])->update(['is_primary' => $imgData['is_primary'] ?? false]);
                    } elseif (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {
                        $path = $this->storage->putFile('games', $imgData['file']);
                        $game->images()->create([
                            'id' => (string) \Illuminate\Support\Str::uuid(),
                            'image_path' => $path,
                            'is_primary' => $imgData['is_primary'] ?? false,
                        ]);
                    }
                }
            }

            if (isset($data['genres'])) {
                $game->genres()->sync($data['genres']);
            } else {
                $game->genres()->detach();
            }
            if (isset($data['networks'])) {
                $game->networks()->sync($data['networks']);
            } else {
                $game->networks()->detach();
            }
            if (isset($data['platforms'])) {
                $game->platforms()->detach();
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], ['url' => $platform['url'] ?? null]);
                }
            } else {
                $game->platforms()->detach();
            }
            if (isset($data['socials'])) {
                $game->socials()->delete();
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            } else {
                $game->socials()->delete();
            }

            TranslationHelper::updateLiteralsFromConfig($game, $request);
            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncGameTranslations($game, $translateLocales, null);
            }

            DB::commit();
            $game->load(['features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'tags']);
            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());
            foreach ($game->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_update_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin update game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Delete a game (admin).
     */
    public function destroy(Game $game)
    {
        try {
            DB::beginTransaction();
            foreach ($game->images as $img) {
                try {
                    $this->storage->delete($img->image_path);
                } catch (\Throwable $e) {
                    Log::warning("Failed to delete image from S3: {$img->image_path}");
                }
            }
            $game->images()->delete();
            $game->features()->delete();
            $game->socials()->delete();
            $game->genres()->detach();
            $game->networks()->detach();
            $game->platforms()->detach();
            $game->delete();
            DB::commit();
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('game_delete_success', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin delete game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Set primary image for a game.
     */
    public function setPrimaryImage(Game $game, $imageId)
    {
        try {
            $game->images()->update(['is_primary' => false]);
            $image = $game->images()->where('id', $imageId)->firstOrFail();
            $image->update(['is_primary' => true]);
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('primary_image_updated', 'messages'));
        } catch (\Exception $e) {
            Log::error('Admin set primary image error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_update_primary_image', 'messages'), 500);
        }
    }

    /**
     * Toggle live status of the game.
     */
    public function toggleLive(Game $game)
    {
        try {
            $game->update(['is_live' => !$game->is_live]);
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_live_status_updated', 'messages'));
        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Delete all translations for the game and related models.
     */
    public function deleteTranslations(Game $game)
    {
        try {
            $totalDeleted = 0;
            $totalDeleted += $this->moduleTranslationService->deleteForReference(Game::class, $game->getKey());
            $game->loadMissing('features');
            foreach ($game->features as $feature) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameFeature::class, $feature->getKey());
            }
            $game->loadMissing('images');
            foreach ($game->images as $image) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameImage::class, $image->getKey());
            }
            $game->loadMissing('socials');
            foreach ($game->socials as $social) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(GameSocial::class, $social->getKey());
            }
            $game->loadMissing('platforms');
            foreach ($game->platforms as $platform) {
                $totalDeleted += $this->moduleTranslationService->deleteForReference(Platform::class, $platform->getKey());
            }
            return ApiResponse::success(
                ['deleted' => $totalDeleted],
                $this->translationService->getTranslationForApiResponse('game_translations_deleted', 'messages') ?? 'Game translations deleted successfully'
            );
        } catch (\Exception $e) {
            Log::error('Admin delete game translations error: ' . $e->getMessage(), ['game_id' => $game->getKey()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Remove translations for a single locale for the game and related models.
     */
    public function deleteTranslationsForLocale(Game $game, string $locale)
    {
        try {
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
                $this->translationService->getTranslationForApiResponse('game_translations_locale_removed', 'messages') ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error('Admin delete game translations for locale error: ' . $e->getMessage(), ['game_id' => $game->getKey(), 'locale' => $locale ?? null]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Update translations for a game (per-locale).
     */
    public function updateTranslations(Request $request, $id)
    {
        try {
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

            $game = Game::findOrFail($id);
            $gameFields = array_intersect_key($data, array_flip(['title', 'tagline', 'description']));
            if (!empty($gameFields)) {
                $translation = $game->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$lang] = array_merge($literals[$lang] ?? [], $gameFields);
                $translation->update(['literals' => $literals]);
            }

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
                }
            }

            if (isset($data['images'])) {
                foreach ($data['images'] as $imgData) {
                    if (!empty($imgData['id'])) {
                        $image = GameImage::findOrFail($imgData['id']);
                        $imageTranslation = $image->translations()->firstOrCreate([], ['literals' => []]);
                        $literals = $imageTranslation->literals ?? [];
                        if (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {
                            $path = $this->storage->putFile('games', $imgData['file']);
                            $literals[$lang] = ['image_path' => $path];
                        } else {
                            $literals[$lang] = ['image_path' => $image->getTranslatedValue('image_path', 'en')];
                        }
                        $imageTranslation->update(['literals' => $literals]);
                    }
                }
            }

            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $socialData) {
                    $social = GameSocial::findOrFail($socialData['id']);
                    $socialTranslation = $social->translations()->firstOrCreate([], ['literals' => []]);
                    $socialLiterals = $socialTranslation->literals ?? [];
                    $socialLiterals[$lang] = array_merge($socialLiterals[$lang] ?? [], ['name' => $socialData['name']]);
                    $socialTranslation->update(['literals' => $socialLiterals]);
                }
            }

            $game->load(['translations', 'features.translations', 'images.translations', 'socials.translations']);
            DB::commit();
            $game = TranslationHelper::applyToModels($game);
            foreach ($game->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl($image->image_path, config('app.aws_temp_url_expires'));
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Admin game translation update error: ' . $e->getMessage(), ['game_id' => $id, 'request' => $request->all()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get all user-created games (admin).
     */
    public function getUserCreatedGames(Request $request)
    {
        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:statuses,id',
            ]);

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
                ->whereNotNull('user_created_games_user_id')
                ->orderByDesc('created_at');

            if ($request->filled('search')) {
                TranslationHelper::applySearch($query, $request->get('search'), ['title', 'description']);
            }
            if ($request->filled('status_id')) {
                $query->where('status_id', $request->get('status_id'));
            }

            $perPage = (int) $request->get('per_page', 20);
            $page = (int) $request->get('page', 1);
            $games = $query->paginate($perPage, ['*'], 'page', $page);

            $games->getCollection()->transform(function ($game) {
                if ($game->images) {
                    foreach ($game->images as $image) {
                        $image->image_url = $this->generatePresignedUrl($image->image_path);
                    }
                }
                return TranslationHelper::applyToModels($game);
            });

            return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('user_created_games_fetched', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('Admin user created games list error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get statuses (GET) or update game status (POST) for admin.
     */
    public function gameStatusManagement(Request $request)
    {
        try {
            if ($request->isMethod('get')) {
                $statuses = Status::with('translations')->orderBy('name')->get()->each->applyTranslations();
                return ApiResponse::success($statuses, $this->translationService->getTranslationForApiResponse('statuses_retrieved', 'messages'));
            }
            $data = $request->validate([
                'game_id' => 'required|uuid|exists:games,id',
                'status_id' => 'required|uuid|exists:statuses,id',
                'remarks' => 'nullable|string',
            ]);
            $game = Game::findOrFail($data['game_id']);
            $game->update([
                'status_id' => $data['status_id'],
                'remarks' => $data['remarks'] ?? $game->remarks,
            ]);
            $game->load(['translations', 'status.translations']);
            $game = TranslationHelper::applyToModels($game);
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_status_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            Log::error('Admin game status management error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Import games from CSV/Excel (admin).
     */
    public function import(Request $request)
    {
        try {
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
            ]);

            $fillableFields = [
                'status_id',
                'title',
                'tagline',
                'description',
                'release_date',
                'download_count',
                'developer',
                'age_rating',
                'in_app_purchases',
                'size',
                'download_link',
                'website_link',
                'active',
            ];

            $validationRules = [
                'status_id' => 'required|uuid|exists:statuses,id',
                'title' => 'required|string|max:255',
                'tagline' => 'nullable|string',
                'description' => 'nullable|string',
                'release_date' => 'nullable|date',
                'download_count' => 'nullable|integer|min:0',
                'developer' => 'nullable|string|max:255',
                'age_rating' => 'nullable|string|max:50',
                'in_app_purchases' => 'nullable|boolean',
                'size' => 'nullable|string|max:50',
                'download_link' => 'nullable|url',
                'website_link' => 'nullable|url',
                'active' => 'nullable|boolean',
            ];

            $result = $this->bulkImportService->import(
                $request->file('file'),
                Game::class,
                $fillableFields,
                $validationRules
            );

            if ($result['error_count'] > 0) {
                return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('game_import_completed_with_errors', 'messages'));
            }
            return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('game_import_success', 'messages'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('Admin game import validation failed', ['errors' => $e->errors()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('game_import_failed', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Exception $e) {
            Log::error('Admin game import failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_import_failed', 'messages'), 500);
        }
    }

    /**
     * Sync game translations to selected locales (admin helper).
     */
    private function syncGameTranslations(Game $game, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $game->load(['features.translations', 'socials.translations']);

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
}
