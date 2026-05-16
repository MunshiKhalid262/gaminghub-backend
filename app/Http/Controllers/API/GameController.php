<?php

namespace App\Http\Controllers\API;

use App\Helpers\DbHelper;
use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use App\Models\{Game, Status, GameFeature, GameImage, GameSocial, GameGenre, GameNetwork, GamePlatform, Platform, GameGameplayFeature, GameReview, Blog, FeaturedCategory};
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\Storage\S3StorageService;
use App\Services\{TagService, RecommendationService, TranslationService, BulkImportService, ModuleTranslationService, ImageService};
use App\Helpers\ApiResponse;
use Illuminate\Support\Facades\{DB, Log};
use Illuminate\Support\Facades\App;
use App\Constants\Role;
use Illuminate\Support\Str;

class GameController extends Controller
{
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected RecommendationService $recommendationService;
    protected TranslationService $translationService;
    protected BulkImportService $bulkImportService;
    protected ModuleTranslationService $moduleTranslationService;
    protected ImageService $imageService;

    public function __construct(
        S3StorageService $storage,
        TagService $tagService,
        RecommendationService $recommendationService,
        TranslationService $translationService,
        BulkImportService $bulkImportService,
        ModuleTranslationService $moduleTranslationService,
        ImageService $imageService

    ) {
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->recommendationService = $recommendationService;
        $this->translationService = $translationService;
        $this->bulkImportService = $bulkImportService;
        $this->moduleTranslationService = $moduleTranslationService;
        $this->imageService = $imageService;
    }
    /**
     * Display a listing of the resource with pagination.
     */
    public function index(Request $request)
    {
        try {
            // Validate query parameters
            $request->validate([
                'per_page'   => 'sometimes|integer|min:1|max:100',
                'page'       => 'sometimes|integer|min:1',
                'search'     => 'sometimes|string|max:255',
                'status_id'  => 'sometimes|uuid|exists:statuses,id',
                'genre_id'   => 'sometimes|uuid|exists:genres,id',
                'network_id' => 'sometimes|uuid|exists:networks,id',
                'fc'         => 'sometimes|string|max:255', // featured category slug
                'dropdown'   => 'sometimes|boolean',
                'all'        => 'sometimes|boolean',
            ]);

            // Exclude admin-only statuses from public listing
            $excludedStatuses = Status::whereIn('name', [
                'Admin Approval Required',
                'Under Review',
                'Rejected',
            ])->pluck('id')->toArray();

            // If dropdown parameter is passed, return only id + title
            if ($request->boolean('dropdown')) {
                $games = Game::with('translations')->select('id', 'title')
                    ->when(!empty($excludedStatuses), function ($query) use ($excludedStatuses) {
                        return $query->whereNotIn('status_id', $excludedStatuses);
                    })
                    ->orderBy('title', 'asc')
                    ->get()->each->applyTranslations();

                return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('games_dropdown_fetched', 'messages'));
            }

            $query = Game::with([
                'translations',
                'features.translations',
                'gameplayFeatures.translations',
                'images.translations',
                'genres.translations',
                'networks.translations',
                'platforms.translations',
                'socials.translations',
                'status.translations',
                'tags'
            ])
                ->when(!empty($excludedStatuses), function ($query) use ($excludedStatuses) {
                    return $query->whereNotIn('status_id', $excludedStatuses);
                });

            // 1. Get the authenticated user from the request.
            $user = auth('sanctum')->user() ?? null;
            if ($user) {
                $user->loadMissing('roles');
            }

            $userTagNames = collect();
            if ($user && $user->hasRole(Role::USER)) {
                // 2. If user is logged in, fetch their saved tag names.
                $userTagNames = $user->tags()->pluck('name');
            }

            // Apply filters
            $this->applyFilters($query, $request);

            if ($request->boolean('all')) {
                $games = $query->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page = (int) $request->get('page', 1);

                // ==========================
                // HYBRID RECOMMENDATION LOGIC
                // ==========================
                $recommended = collect();
                $fallback = collect();

                if ($userTagNames->isNotEmpty()) {
                    // Clone original query for recommendations
                    $recommendationQuery = clone $query;
                    $this->recommendationService->apply($recommendationQuery, 'games', $userTagNames->all());

                    // Get recommended items for this page
                    $recommended = $recommendationQuery
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    // Calculate how many more items are needed to fill the page
                    $remainingSlots = $perPage - $recommended->count();

                    if ($remainingSlots > 0) {
                        // Get fallback (non-recommended) items
                        $fallback = (clone $query)
                            ->whereNotIn('id', $recommended->pluck('id'))
                            ->orderByDesc('created_at')
                            ->skip(($page - 1) * $perPage) // ensure consistent pagination on fallback pool
                            ->take($remainingSlots)
                            ->get();
                    }
                } else {
                    // No recommendations available — fallback to normal order
                    $query->orderByDesc('created_at');
                    $recommended = collect();
                    $fallback = $query->skip(($page - 1) * $perPage)->take($perPage)->get();
                }

                // Merge both lists (recommended first)
                $merged = $recommended->merge($fallback);

                // Maintain pagination structure
                $total = $query->count(); // total count of all games (recommended + non)
                $games = new \Illuminate\Pagination\LengthAwarePaginator(
                    $merged,
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );
            }

            $collection = $games instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $games->getCollection()
                : $games;

            $collection->each(function ($game) use ($user) {
                if ($user && $user->hasRole(Role::USER)) {
                    DbHelper::logAndIncrement($game, 'list_view', $user->id);
                }

                foreach ($game->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                $this->applyGameTranslations($game);
            });

            return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('game_fetch_success', 'messages'));
        } catch (\Exception $e) {
            \Log::error('Game List Error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500, ['exception' => $e->getMessage()]);
        }
    }

    /**
     * List all games created by the authenticated user (paginated)
     */
    public function myCreatedGames(Request $request)
    {
        try {
            // Get authenticated user
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('authentication_required', 'messages'), 401);
            }

            // Validate query parameters
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:statuses,id',
            ]);

            // Build query for user's created games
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
                ->where('user_created_games_user_id', $user->id)
                ->orderByDesc('created_at');

            // Apply search filter
            if ($request->filled('search')) {
                TranslationHelper::applySearch($query, $request->get('search'), ['title', 'description']);
            }

            // Apply status filter
            if ($request->filled('status_id')) {
                $query->where('status_id', $request->get('status_id'));
            }

            // Pagination
            $perPage = (int) $request->get('per_page', 20);
            $page = (int) $request->get('page', 1);

            $games = $query->paginate($perPage, ['*'], 'page', $page);

            // Process each game
            $games->getCollection()->each(function ($game) use ($user) {
                // Add presigned URLs for images
                foreach ($game->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                // Apply translations
                $this->applyGameTranslations($game);
            });

            return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('my_created_games_fetched', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('My Created Games List Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get a specific game by ID created by the authenticated user
     */
    public function myCreatedGame(Request $request, $id)
    {
        try {
            // Get authenticated user
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('authentication_required', 'messages'), 401);
            }

            // Validate game ID
            $request->merge(['id' => $id]);
            $request->validate([
                'id' => 'required|uuid|exists:games,id',
            ]);

            // Get the game with all relationships
            $game = Game::with([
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
                ->where('id', $id)
                ->where('user_created_games_user_id', $user->id)
                ->first();

            // Check if game exists and was created by the user
            if (!$game) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found_or_not_owned', 'messages'), 404);
            }

            // Add presigned URLs for images
            foreach ($game->images as $image) {
                $image->image_url = $this->generatePresignedUrl($image->image_path);
            }

            // Apply translations
            $this->applyGameTranslations($game);

            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('my_created_game_fetched', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('My Created Game Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'game_id' => $id,
                'user_id' => $request->user('sanctum')?->id
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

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

        // Filter by featured category slug (fc)
        if ($request->filled('fc')) {
            $slug = $request->get('fc');
            $query->whereHas('featuredCategories', function ($q) use ($slug) {
                $q->where('featured_categories.slug', $slug);
            });
        }
    }

    private function applyGameTranslations($game)
    {
        $game->applyTranslations();
        $relations = ['features', 'gameplayFeatures', 'images', 'genres', 'networks', 'platforms', 'socials'];

        foreach ($relations as $relation) {
            $game->$relation?->each->applyTranslations();
        }

        $game->status?->applyTranslations();
    }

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
     * List all featured categories (admin).
     */
    public function featuredCategories()
    {
        try {
            $categories = FeaturedCategory::orderBy('name')->get(['id', 'name', 'slug']);
            return ApiResponse::success($categories, 'Featured categories fetched successfully');
        } catch (\Throwable $e) {
            \Log::error('Featured categories fetch error: ' . $e->getMessage());
            return ApiResponse::error('Failed to fetch featured categories', 500);
        }
    }

    /**
     * Sync featured categories for a given game (admin).
     */
    public function syncFeaturedCategories(Request $request, Game $game)
    {
        try {
            $data = $request->validate([
                'featured_category_ids' => 'array',
                'featured_category_ids.*' => 'uuid|exists:featured_categories,id',
            ]);

            $ids = $data['featured_category_ids'] ?? [];
            $game->featuredCategories()->sync($ids);

            return ApiResponse::success(
                ['featured_category_ids' => $ids],
                'Featured categories updated successfully'
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            \Log::error('Sync featured categories error: ' . $e->getMessage(), ['game_id' => $game->id]);
            return ApiResponse::error('Failed to update featured categories', 500);
        }
    }



    /**
     * Store a newly created resource in storage.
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
                'gameplay_features' => 'nullable|array',
                'images' => 'nullable|array',
                'images.*.file' => 'sometimes|file|image|max:5120',
                'images.*.is_primary' => 'nullable|boolean',
                'genres' => 'required|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'platforms' => 'nullable|array',
                'socials' => 'nullable|array',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                'tags' => 'required|array',
                'tags.*' => 'string',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
                'featured_category_ids' => 'nullable|array',
                'featured_category_ids.*' => 'uuid|exists:featured_categories,id',
            ]);

            $user = $request->user('sanctum') ?? null;

            // Create game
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

            // Handle Tags
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }


            //  Features
            if (!empty($data['features'])) {
                foreach ($request->features as $feature) {
                    GameFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'],
                    ]);
                }
            }

            // Gameplay Features
            if (!empty($data['gameplay_features'])) {
                foreach ($request->gameplay_features as $feature) {
                    GameGameplayFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'] ?? null,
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

            //  Genres
            if (!empty($data['genres'])) {
                $game->genres()->attach($data['genres']);
            }

            //  Networks
            if (!empty($data['networks'])) {
                $game->networks()->attach($data['networks']);
            }

            //  Platforms (with URL)
            if (!empty($data['platforms'])) {
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }

            //  Socials
            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            // Featured categories
            $game->featuredCategories()->sync($data['featured_category_ids'] ?? []);

            // Auto-translation: same as Tournament – sync translatable fields to selected locales
            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncGameTranslations($game, $translateLocales, null);
            }

            // Reload with relations
            $game->load(['features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'tags', 'featuredCategories']);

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
            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());
            DB::commit();
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_create_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Add game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Register a new game by user (requires approval)
     */
    public function registerNewGame(Request $request)
    {
        try {
            DB::beginTransaction();

            // Get Admin Approval Required status (will be set as status_id)
            $approvalRequiredStatus = Status::where('name', 'Admin Approval Required')->first();
            if (!$approvalRequiredStatus) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('approval_status_not_found', 'messages'), 404);
            }

            $data = $request->validate([
                'title' => 'required|string|max:255|unique:games',
                'tagline' => 'nullable|string',
                'description' => 'nullable|string',
                'release_date' => 'nullable|date',
                'developer' => 'nullable|string',
                'download_link' => 'nullable|string',
                'website_link' => 'nullable|string',
                'age_rating' => 'nullable|string|max:20',
                'in_app_purchases' => 'nullable|string|max:50',
                'size' => 'nullable|string|max:50',
                // User Created Games Fields
                'user_created_games_trailer_url' => 'nullable|url',
                'user_created_games_support_contact_email' => 'nullable|email',
                'user_created_games_anti_cheat_notes' => 'nullable|string',
                'user_created_games_legal_rights_confirmation' => 'nullable|boolean',
                'user_created_games_category' => 'nullable|string|max:255',
                // Media & Assets
                'images' => 'nullable|array',
                'images.*.file' => 'required_with:images|file|image|max:5120', // max 5MB
                'images.*.is_primary' => 'nullable|boolean',
                // Relationships
                'genres' => 'nullable|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'networks.*' => 'uuid|exists:networks,id',
                'platforms' => 'nullable|array',
                'platforms.*.id' => 'required_with:platforms|uuid|exists:platforms,id',
                'platforms.*.url' => 'nullable|url',
                'socials' => 'nullable|array',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                // Tags - array of tag names (strings)
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:255',
            ]);

            // Get authenticated user
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('authentication_required', 'messages'), 401);
            }

            // Create game with Approval_Required status and user_created_games fields
            $game = Game::create([
                'title' => $data['title'],
                'tagline' => $data['tagline'] ?? null,
                'description' => $data['description'] ?? null,
                'release_date' => $data['release_date'] ?? null,
                'status_id' => $approvalRequiredStatus->id,
                'download_link' => $data['download_link'] ?? null,
                'developer' => $data['developer'] ?? null,
                'website_link' => $data['website_link'] ?? null,
                'age_rating' => $data['age_rating'] ?? null,
                'in_app_purchases' => $data['in_app_purchases'] ?? null,
                'size' => $data['size'] ?? null,
                // User Created Games Fields
                'user_created_games_trailer_url' => $data['user_created_games_trailer_url'] ?? null,
                'user_created_games_support_contact_email' => $data['user_created_games_support_contact_email'] ?? null,
                'user_created_games_anti_cheat_notes' => $data['user_created_games_anti_cheat_notes'] ?? null,
                'user_created_games_legal_rights_confirmation' => $data['user_created_games_legal_rights_confirmation'] ?? false,
                'user_created_games_submitted_date' => now(),
                'user_created_games_category' => $data['user_created_games_category'] ?? null,
                'user_created_games_user_id' => $user->id, // Store authenticated user ID
            ]);

            // Handle Tags - TagService will create if not exists, then map
            if (!empty($data['tags'])) {
                $this->tagService->syncTags($game, $data['tags']);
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

            // Handle Genres
            if (!empty($data['genres'])) {
                $game->genres()->attach($data['genres']);
            }

            // Handle Networks
            if (!empty($data['networks'])) {
                $game->networks()->attach($data['networks']);
            }

            // Handle Platforms (with URL)
            if (!empty($data['platforms'])) {
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }

            // Handle Socials
            if (!empty($data['socials'])) {
                foreach ($data['socials'] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            // Reload with relations
            $game->load(['translations', 'features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'status.translations', 'tags']);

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

            $game = TranslationHelper::applyToModels($game);
            DB::commit();
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_registration_success', 'messages'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('User game registration error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Update a user-created game (only games with "Approval Required" status)
     */
    public function updateUserGame(Request $request, Game $game)
    {
        try {
            DB::beginTransaction();

            // Check if this is a user-created game (has "Approval Required" status)
            $approvalRequiredStatus = Status::where('name', 'Admin Approval Required')->first();
            if (!$approvalRequiredStatus) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_user_created', 'messages'), 403);
            }

            Log::info('Update User Game - Request received', [
                'game_id' => $game->id,
                'request_data' => $request->all()
            ]);

            $data = $request->validate([
                'title' => 'sometimes|string|max:255|unique:games,title,' . $game->id,
                'tagline' => 'sometimes|nullable|string',
                'description' => 'sometimes|nullable|string',
                'release_date' => 'sometimes|nullable|date',
                'developer' => 'sometimes|nullable|string',
                'download_link' => 'sometimes|nullable|string',
                'website_link' => 'sometimes|nullable|string',
                'age_rating' => 'sometimes|nullable|string|max:20',
                'in_app_purchases' => 'sometimes|nullable|string|max:50',
                'size' => 'sometimes|nullable|string|max:50',
                // User Created Games Fields
                'user_created_games_trailer_url' => 'sometimes|nullable|url',
                'user_created_games_support_contact_email' => 'sometimes|nullable|email',
                'user_created_games_anti_cheat_notes' => 'sometimes|nullable|string',
                'user_created_games_legal_rights_confirmation' => 'sometimes|nullable|boolean',
                'user_created_games_category' => 'sometimes|nullable|string|max:255',
                // Media & Assets
                'images' => 'nullable|array',
                'images.*.id' => 'sometimes|uuid|exists:game_images,id',
                'images.*.file' => 'sometimes|file|image|max:5120', // max 5MB
                'images.*.is_primary' => 'nullable|boolean',
                'remove_image_ids' => 'nullable|array',
                'remove_image_ids.*' => 'uuid|exists:game_images,id',
                // Relationships
                'genres' => 'nullable|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'networks.*' => 'uuid|exists:networks,id',
                'platforms' => 'nullable|array',
                'platforms.*.id' => 'required_with:platforms|uuid|exists:platforms,id',
                'platforms.*.url' => 'nullable|url',
                'socials' => 'nullable|array',
                'socials.*.id' => 'sometimes|uuid|exists:game_socials,id',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                'remove_social_ids' => 'nullable|array',
                'remove_social_ids.*' => 'uuid|exists:game_socials,id',
                // Tags - array of tag names (strings)
                'tags' => 'nullable|array',
                'tags.*' => 'string|max:255',
            ]);

            // Get authenticated user
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('authentication_required', 'messages'), 401);
            }

            // Update basic game fields (excluding translatable fields)
            $updateData = [];
            $allowedFields = [
                'release_date',
                'developer',
                'download_link',
                'website_link',
                'age_rating',
                'in_app_purchases',
                'size',
                'user_created_games_trailer_url',
                'user_created_games_support_contact_email',
                'user_created_games_anti_cheat_notes',
                'user_created_games_legal_rights_confirmation',
                'user_created_games_category'
            ];

            // Check request directly for fields (not just validated data)
            foreach ($allowedFields as $field) {
                // Check if field exists in request (even if null)
                if ($request->has($field)) {
                    $updateData[$field] = $request->input($field);
                }
            }

            Log::info('Update User Game - Prepared update data', [
                'game_id' => $game->id,
                'updateData' => $updateData,
                'validated_data' => $data
            ]);

            // Always update user_created_games_user_id with authenticated user ID
            $updateData['user_created_games_user_id'] = $user->id;

            // Update the game if there's any data to update
            if (!empty($updateData)) {
                $game->update($updateData);
                Log::info('Game updated successfully', [
                    'game_id' => $game->id,
                    'updated_fields' => array_keys($updateData)
                ]);
            }

            // Handle translatable fields (title, tagline, description) using TranslationHelper
            // This will update both the main field and translations
            if ($request->has('title') || $request->has('tagline') || $request->has('description')) {
                // Update translatable fields directly in the game table
                $translatableUpdate = [];
                if ($request->has('title')) {
                    $translatableUpdate['title'] = $request->input('title');
                }
                if ($request->has('tagline')) {
                    $translatableUpdate['tagline'] = $request->input('tagline');
                }
                if ($request->has('description')) {
                    $translatableUpdate['description'] = $request->input('description');
                }

                if (!empty($translatableUpdate)) {
                    $game->update($translatableUpdate);
                    Log::info('Translatable fields updated', [
                        'game_id' => $game->id,
                        'translatable_fields' => $translatableUpdate
                    ]);
                }

                // Also update translations using TranslationHelper
                TranslationHelper::updateLiteralsFromConfig($game, $request);
            }

            // Handle Tags
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            // Handle removing images
            if (!empty($data['remove_image_ids'])) {
                $imagesToDelete = $game->images()->whereIn('id', $data['remove_image_ids'])->get();
                foreach ($imagesToDelete as $img) {
                    try {
                        $this->storage->delete($img->image_path);
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete image from S3: {$img->image_path}");
                    }
                    $img->delete();
                }
            }

            //  Images (S3 upload)
            // Process incoming images
            if ($request->has('images')) {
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

            // Handle Genres
            if (isset($data['genres'])) {
                $game->genres()->sync($data['genres'] ?? []);
            }

            // Handle Networks
            if (isset($data['networks'])) {
                $game->networks()->sync($data['networks'] ?? []);
            }

            // Handle Platforms
            if (isset($data['platforms'])) {
                $game->platforms()->detach();
                foreach ($data['platforms'] ?? [] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            }

            // Handle socials - delete all existing and create new ones (like admin update)
            if (isset($data['socials'])) {
                // Delete all existing socials first
                $game->socials()->delete();

                // Create new socials
                foreach ($data['socials'] ?? [] as $social) {
                    GameSocial::create([
                        'game_id' => $game->id,
                        'name' => $social['name'],
                        'url' => $social['url'] ?? null,
                    ]);
                }
            }

            // Reload with relations
            $game->load(['translations', 'features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'status.translations', 'tags']);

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

            $game = TranslationHelper::applyToModels($game);
            DB::commit();
            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_update_success', 'messages'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('User game update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Game $game, Request $request)
    {
        try {
            // Resolve authenticated user (Sanctum first, then default guards, then request)
            $user = auth('sanctum')->user() ?? auth()->user() ?? $request->user('sanctum');
            if ($user) {
                $user->loadMissing('roles');
            }
            // Block admin-only statuses for non-creators
            $blockedStatuses = Status::whereIn('name', [
                'Admin Approval Required',
                'Under Review',
                'Rejected',
            ])->pluck('id')->toArray();

            // Check if game is created by the current user (guest/user null = not creator)
            $isUserCreatedGame = $user ? ($user->id === $game->user_created_games_user_id) : false;

            // If not user's own game, block if status is in blocked list
            if (!$isUserCreatedGame && !empty($blockedStatuses) && in_array($game->status_id, $blockedStatuses, true)) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages') ?? 'Game not found', 404);
            }

            $game->load([
                'translations',
                'features.translations',
                'gameplayFeatures.translations',
                'images.translations',
                'genres.translations',
                'networks.translations',
                'platforms.translations',
                'socials.translations',
                'tags',
                'featuredCategories',
            ]);

            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());

            // Increment the detail_view column once per user
            if ($user && $user->hasRole(Role::USER)) {
                DbHelper::logAndIncrement($game, 'detail_view', $user->id);
            }

            // 🖼 Add presigned URLs for images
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

            // Special handling for Game Details page (page=gamedetails or page=pagedetails)
            $pageContext = $request->query('page');
            if (in_array($pageContext, ['gamedetails'], true)) {
                // TODO: customize this response later as per requirements
                $platforms = $game->platforms->pluck('name');
                // Use presigned image_url if available; fallback to raw image_path
                $primaryImageModel = $game->images->firstWhere('is_primary', true);
                $primaryImage = $primaryImageModel?->image_url ?? $primaryImageModel?->image_path ?? null;

                // Calculate review stats from GameReview table (verified only)
                $reviewsQuery = GameReview::where('game_id', $game->id)
                    ->where('status', 'verified');
                $reviewsCount = $reviewsQuery->count();
                $averageRating = $reviewsCount > 0 ? round((float) $reviewsQuery->avg('rating'), 1) : 0.0;

                // Fetch latest 3 published blogs that share at least one tag with this game
                $relatedBlogs = Blog::with(['images', 'tags'])
                    ->where('status', 'published')
                    ->where('is_published', true)
                    ->whereHas('tags', function ($q) use ($game) {
                        $tagIds = $game->tags->pluck('id');
                        if ($tagIds->isNotEmpty()) {
                            $q->whereIn('tags.id', $tagIds);
                        } else {
                            // if game has no tags, no related blogs
                            $q->whereRaw('1 = 0');
                        }
                    })
                    ->orderByDesc('published_at')
                    ->limit(3)
                    ->get();

                // Add presigned URLs for blog images (same pattern as BlogController)
                foreach ($relatedBlogs as $blogItem) {
                    foreach ($blogItem->images as $image) {
                        try {
                            $image->image_url = $this->storage->presignedDownloadUrl(
                                $image->image_path,
                                config('app.aws_temp_url_expires')
                            );
                        } catch (\Throwable $e) {
                            $image->image_url = null;
                        }
                    }
                }

                $GameDetailsData = [
                    "GameDetailsHero" => [
                        "primary_image" => $primaryImage,
                        "genre_tag" => $game->genres->pluck('name')->values()->first(),
                        "title" => $game->title,
                        "tagline" => $game->tagline,
                        "game_overview_stats" => [
                            "rating" => 4.5,
                            "players" => number_format(1000000, 0, '.', ','),
                            "year" => date('Y', strtotime($game->release_date)),
                        ],
                        "download_link" => $game->download_link,
                        "website_link" => $game->website_link,
                    ],

                    "GameOverview" => [
                        "description" => $game->description,
                        "game_info" => [
                            "genre" => $game->genres->pluck('name')->values(),
                            "tags" => $game->tags->pluck('name')->values(),
                            "developer" => $game->developer,
                            "release_date" => $game->release_date,
                            "file_size" => $game->size,
                            "socials" => $game->socials->map(fn($social) => [
                                'title' => $social->name,
                                'link' => $social->url,
                            ])->values(),
                        ],
                        "key_features" => $game->features->pluck('title')->values(),
                        "gameplay_features" => $game->gameplayFeatures
                            ->sortBy('created_at')
                            ->pluck('title')
                            ->values(),
                    ],

                    "GameMediaGallery" => [
                        "primary_image" => $primaryImage,
                        "images" => $game->images
                            ->reject(function ($img) use ($primaryImage) {
                                $current = $img->image_url ?? $img->image_path;
                                return $primaryImage && $current === $primaryImage;
                            })
                            ->map(function ($img) {
                                return $img->image_url ?? $img->image_path;
                            })
                            ->filter()
                            ->values(),
                    ],

                    "GameArticles" => [
                        "articles" => $relatedBlogs->map(function (Blog $blog) {
                            $primaryImageModel = $blog->images->firstWhere('is_primary', true)
                                ?? $blog->images->first();

                            $primaryImage = $primaryImageModel?->image_url ?? $primaryImageModel?->image_path ?? null;

                            return [
                                "title" => $blog->title,
                                "description" => $blog->summary,
                                "image" => $primaryImage,
                                // Blog slug for frontend routing (e.g. understanding-anxiety-causes-symptoms-and-how-to-manage-it)
                                "slug" => $blog->slug,
                                // Public blog URL – still provided for convenience
                                "link" => url('/blogs/' . ($blog->slug ?? $blog->id)),
                                "published_at" => optional($blog->published_at)->toDateString(),
                                "read_time" => $blog->read_time ?? null,
                            ];
                        })->values(),
                    ],

                    "GameDownload" => [
                        "download_link" => $game->download_link,
                        "platforms" => $platforms
                    ],

                    "GameAnalytics" => [
                        "download_count" => $game->download_count ?? 100,
                        "active_users" => number_format(100, 0, '.', ','),
                        "avarage_rating" => $averageRating,
                        "reviews_count" => number_format($reviewsCount, 0, '.', ','),
                    ]
                ];
                return ApiResponse::success($GameDetailsData, $this->translationService->getTranslationForApiResponse('game_details_success', 'messages'));
            }


            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_details_success', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            \Log::error('Game details error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    /**
     * Update the specified resource in storage.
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
                'gameplay_features' => 'nullable|array',
                'images' => 'nullable|array',
                'images.*.id' => 'sometimes|uuid|exists:game_images,id',
                'images.*.file' => 'sometimes|file|image|max:5120',
                'images.*.is_primary' => 'nullable|boolean',
                'genres' => 'nullable|array',
                'genres.*' => 'uuid|exists:genres,id',
                'networks' => 'nullable|array',
                'platforms' => 'nullable|array',
                'socials' => 'nullable|array',
                'socials.*.name' => 'required_with:socials|string|max:255',
                'socials.*.url' => 'nullable|url',
                'tags' => 'required|array',
                'tags.*' => 'string',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
                'featured_category_ids' => 'nullable|array',
                'featured_category_ids.*' => 'uuid|exists:featured_categories,id',
            ]);

            // Update basic fields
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

            // Handle Tags
            if (array_key_exists('tags', $data)) {
                $this->tagService->syncTags($game, $data['tags']);
            }

            // Replace features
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

            // Replace gameplay features
            if (isset($data['gameplay_features'])) {
                $game->gameplayFeatures()->delete();
                foreach ($data['gameplay_features'] as $feature) {
                    GameGameplayFeature::create([
                        'game_id' => $game->id,
                        'title' => $feature['title'],
                        'description' => $feature['description'] ?? null,
                    ]);
                }
            } else {
                $game->gameplayFeatures()->delete();
            }

            // Update images
            if (isset($data['images'])) {
                $incomingIds = collect($data['images'])->pluck('id')->filter()->toArray();
                $imagesToDelete = $game->images()->whereNotIn('id', $incomingIds)->get();

                foreach ($imagesToDelete as $img) {
                    $this->storage->delete($img->image_path);
                    $img->delete();
                }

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

            // Update genres
            if (isset($data['genres'])) {
                $game->genres()->sync($data['genres']);
            } else {
                $game->genres()->detach();
            }

            // Update networks
            if (isset($data['networks'])) {
                $game->networks()->sync($data['networks']);
            } else {
                $game->networks()->detach();
            }

            // Update platforms
            if (isset($data['platforms'])) {
                $game->platforms()->detach();
                foreach ($data['platforms'] as $platform) {
                    $game->platforms()->attach($platform['id'], [
                        'url' => $platform['url'] ?? null,
                    ]);
                }
            } else {
                $game->platforms()->detach();
            }

            // Update socials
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

            // Featured categories
            $game->featuredCategories()->sync($data['featured_category_ids'] ?? []);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($game, $request);

            // Auto-translation: same as Tournament – sync translatable fields to selected locales
            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncGameTranslations($game, $translateLocales, null);
            }

            DB::commit();

            // Reload with relations
            $game->load(['features.translations', 'images.translations', 'genres.translations', 'networks.translations', 'platforms.translations', 'socials.translations', 'tags', 'featuredCategories']);
            // prepare array for output
            $game = TranslationHelper::applyToModels($game);
            $game->setAttribute('translated_languages', $game->getAvailableTranslationLocales());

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

            return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_update_success', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Update game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }



    /**
     * Delete all translations for the given game: the game itself and related translatable models
     * (GameFeature, GameImage, GameSocial, Platform). Uses ModuleTranslationService::deleteForReference.
     */
    public function deleteTranslations(Game $game)
    {
        try {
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
    public function destroy(Game $game)
    {
        try {
            DB::beginTransaction();

            // Delete images from S3 and DB
            foreach ($game->images as $img) {
                try {
                    $this->storage->delete($img->image_path);
                } catch (\Throwable $e) {
                    \Log::warning("Failed to delete image from S3: {$img->image_path}");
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
            \Log::error('Delete game error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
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
     * List paginated public reviews for a game (status = verified only).
     */
    public function reviews(Request $request, Game $game)
    {
        try {
            $perPage = (int) $request->get('per_page', 10);
            $page = (int) $request->get('page', 1);

            $query = $game->reviews()
                ->where('status', 'verified')
                ->orderByDesc('created_at');

            $paginator = $query->paginate($perPage, ['*'], 'page', $page);

            $mapped = $paginator->getCollection()->map(function (GameReview $review) {
                return [
                    'id' => $review->id,
                    'name' => $review->guest_name ?? optional($review->user)->name ?? 'Anonymous',
                    'rating' => (float) $review->rating,
                    'text' => $review->comment,
                    'created_at' => $review->created_at,
                ];
            });

            $paginator->setCollection($mapped);

            return ApiResponse::success(
                $paginator,
                $this->translationService->getTranslationForApiResponse('game_reviews_fetched', 'messages') ?? 'Game reviews fetched successfully'
            );
        } catch (\Exception $e) {
            Log::error('Fetch game reviews error: ' . $e->getMessage(), [
                'game_id' => $game->id ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? 'Failed to fetch game reviews',
                500
            );
        }
    }

    /**
     * Store a new review for a game (guest or authenticated user).
     */
    public function storeReview(Request $request, Game $game)
    {
        try {
            $user = $request->user('sanctum'); // may be null for guest

            $data = $request->validate([
                'name' => 'nullable|string|max:100',
                'rating' => 'required|numeric|min:0.5|max:5',
                'comment' => 'required|string|max:1000',
            ]);

            $review = new GameReview();
            $review->id = (string) Str::uuid();
            $review->game_id = $game->id;
            $review->rating = $data['rating'];
            $review->comment = $data['comment'];

            if ($user) {
                $review->user_id = $user->id;
                $review->guest_name = $data['name'] ?? $user->name;
            } else {
                $review->guest_name = $data['name'] ?? 'Guest';
            }

            // status + moderator_note will be handled by GameReview::creating() with AI
            $review->save();

            return ApiResponse::success(
                [
                    'id' => $review->id,
                    'status' => $review->status,
                ],
                $review->status === 'verified'
                    ? ($this->translationService->getTranslationForApiResponse('game_review_created', 'messages') ?? 'Review submitted and verified!')
                    : ($this->translationService->getTranslationForApiResponse('game_review_moderation_pending', 'messages') ?? 'Review submitted and pending verification.'
                    )
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('Store game review error: ' . $e->getMessage(), [
                'game_id' => $game->id ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? 'Failed to submit review',
                500
            );
        }
    }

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

            // ----------------------
            // Update Game translations
            // ----------------------
            $gameFields = array_intersect_key($data, array_flip(['title', 'tagline', 'description']));
            if (!empty($gameFields)) {
                $translation = $game->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$lang] = array_merge($literals[$lang] ?? [], $gameFields);
                $translation->update(['literals' => $literals]);

                \Log::debug('[GameTranslation][UPDATE] Game translations updated', [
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

                    \Log::debug('[GameTranslation][UPDATE] Feature translation updated', [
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

    /**
     * Get all user-created games (games with user_created_games_user_id)
     */
    public function getUserCreatedGames(Request $request)
    {
        try {
            // Validate query parameters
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

            // Apply search filter
            if ($request->filled('search')) {
                TranslationHelper::applySearch($query, $request->get('search'), ['title', 'description']);
            }

            // Apply status filter
            if ($request->filled('status_id')) {
                $query->where('status_id', $request->get('status_id'));
            }

            // Pagination
            $perPage = (int) $request->get('per_page', 20);
            $page = (int) $request->get('page', 1);

            $games = $query->paginate($perPage, ['*'], 'page', $page);

            // Process each game
            $games->getCollection()->transform(function ($game) {
                // Add presigned URLs for images
                if ($game->images) {
                    foreach ($game->images as $image) {
                        $image->image_url = $this->generatePresignedUrl($image->image_path);
                    }
                }

                // Apply translations using TranslationHelper for recursive translation application
                // This ensures all relations (socials, platforms, tags, genres, networks, features, images, status) are properly translated
                return TranslationHelper::applyToModels($game);
            });

            return ApiResponse::success($games, $this->translationService->getTranslationForApiResponse('user_created_games_fetched', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('User Created Games List Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get all statuses (GET) or Update game status (POST)
     */
    public function gameStatusManagement(Request $request)
    {
        try {
            if ($request->isMethod('get')) {
                // GET: Return all statuses
                $statuses = Status::with('translations')->orderBy('name')->get()->each->applyTranslations();
                return ApiResponse::success($statuses, $this->translationService->getTranslationForApiResponse('statuses_retrieved', 'messages'));
            } else {
                // POST: Update game status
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

                // Reload with relations
                $game->load(['translations', 'status.translations']);
                $game = TranslationHelper::applyToModels($game);

                return ApiResponse::success($game, $this->translationService->getTranslationForApiResponse('game_status_updated', 'messages'));
            }
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            Log::error('Game Status Management Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Import games from CSV/Excel file
     * Excludes: images, genres, networks, platforms, features, socials, tags
     * Uses recursive processing to handle large datasets
     */
    public function import(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Game bulk import process started...");
        try {
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
            ]);

            // Define fillable fields (excluding external table fields)
            // Only include fields that exist in Game model's fillable array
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
                // Excluded: images, genres, networks, platforms, features, socials, tags
                // Excluded: user_created_games_* fields (handled separately)
                // Excluded: list_view, detail_view, download, like (auto-managed)
            ];

            // Define validation rules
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

            // Process import using BulkImportService
            $result = $this->bulkImportService->import(
                $request->file('file'),
                Game::class,
                $fillableFields,
                $validationRules
            );

            Log::info(__METHOD__ . "(" . __LINE__ . "): Game bulk import completed", [
                'imported_count' => $result['imported_count'],
                'error_count' => $result['error_count']
            ]);

            if ($result['error_count'] > 0) {
                return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('game_import_completed_with_errors', 'messages'));
            }

            return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('game_import_success', 'messages'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Validation failed", ['errors' => $e->errors()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('game_import_failed', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Game import failed", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('game_import_failed', 'messages'), 500);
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
}
