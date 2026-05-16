<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Tournament;
use App\Models\TournamentImage;
use App\Models\TournamentRule;
use App\Models\TournamentRegistrationStep;
use App\Models\TournamentFormat;
use App\Models\TournamentStatus;
use App\Models\TournamentBracketType;
use App\Models\TournamentFaq;
use App\Models\TournamentPrizeBreakup;
use App\Models\TournamentRewardType;
use App\Models\TeamsTournamentRegistration;
use App\Models\SoloTournamentRegistration;
use App\Models\SoloTournamentPoints;
use App\Models\TeamTournamentPoints;
use App\Models\TournamentFollow;
use Illuminate\Http\Request;
use App\Helpers\ApiResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\Storage\S3StorageService;
use App\Services\{TagService, RecommendationService, TranslationService, BulkImportService, ModuleTranslationService, ImageService};
use App\Services\Mail\MailerContract;
use App\Constants\EmailTemplate as EmailTemplateConst;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Arr;
use App\Helpers\TranslationHelper;
use App\Helpers\IcsGenerator;
use App\Constants\Role;
use App\Helpers\DbHelper;
use App\Constants\TournamentStatus as TournamentStatusConstant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class TournamentController extends Controller
{
    protected S3StorageService $storage;
    protected TagService $tagService;
    protected RecommendationService $recommendationService;
    protected TranslationService $translationService;
    protected BulkImportService $bulkImportService;
    protected MailerContract $mailer;
    protected ModuleTranslationService $moduleTranslationService;
    protected ImageService $imageService;

    public function __construct(
        S3StorageService $storage,
        TagService $tagService,
        RecommendationService $recommendationService,
        TranslationService $translationService,
        BulkImportService $bulkImportService,
        MailerContract $mailer,
        ModuleTranslationService $moduleTranslationService,
        ImageService $imageService
    ) {
        $this->storage = $storage;
        $this->tagService = $tagService;
        $this->recommendationService = $recommendationService;
        $this->translationService = $translationService;
        $this->bulkImportService = $bulkImportService;
        $this->mailer = $mailer;
        $this->moduleTranslationService = $moduleTranslationService;
        $this->imageService = $imageService;
    }

    /**
     * App solo index uses live/upcoming visibility; admin solo listing shows all tournaments.
     */
    protected function shouldApplyPublicSoloListingVisibilityFilter(): bool
    {
        return true;
    }

    /**
     * App index uses live/upcoming visibility; admin listing shows all tournaments.
     */
    protected function shouldApplyPublicIndexVisibilityFilter(): bool
    {
        return true;
    }

    /**
     * Tag-based recommendations on paginated lists (public app); disabled for admin listings.
     */
    protected function shouldApplyTagRecommendationsToListing(): bool
    {
        return true;
    }

    // List tournaments with pagination + search
    public function index(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering index");
        try {
            // Validate params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:tournament_statuses,id',
                'category_id' => 'sometimes|uuid|exists:tournament_bracket_types,id',
                'all' => 'sometimes|boolean',
                'is_featured' => 'sometimes|boolean',
                'dropdown' => 'sometimes|boolean',
                'tournament_type' => 'sometimes|string|in:solo,team,teams',
                'type' => 'sometimes|string|in:solo,team,teams',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Validation successful for list request.");

            // Dropdown Mode (Lightweight)
            if ($request->boolean('dropdown')) {
                $tournaments = Tournament::query()
                    ->select('id', 'name') // adjust if using 'title'
                    ->when($request->search, function ($q) use ($request) {
                        $q->where('name', 'like', '%' . $request->search . '%');
                    })
                    ->orderBy('name', 'asc')
                    ->limit(50)
                    ->get()
                    ->map(function ($tournament) {
                        return [
                            'id' => $tournament->id,
                            'title' => $tournament->name ?? 'Untitled',
                        ];
                    });

                return ApiResponse::success(
                    $tournaments,
                    $this->translationService->getTranslationForApiResponse('tournaments_dropdown_fetched', 'messages')
                );
            }

            $query = Tournament::with([
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags'
            ]);

            // 1. Get the authenticated user from the request.
            $user = auth('sanctum')->user() ?? Auth::guard('sanctum')->user();
            $userId = $user?->id ?? null;
            if ($user) {
                $user->loadMissing('roles');
            }

            $userTagNames = collect();
            if (
                $this->shouldApplyTagRecommendationsToListing()
                && $user
                && $user->hasRole(Role::USER)
                && !$request->has('is_featured')
            ) {
                // 2. If user is logged in, fetch their saved tag names.
                $userTagNames = $user->tags()->pluck('name');
            }

            // Apply filters
            $this->applyFilters($query, $request);
            if ($this->shouldApplyPublicIndexVisibilityFilter()) {
                // Public listing: only show live + upcoming tournaments
                $this->applyLiveAndUpcomingFilter($query);
            }

            if ($request->boolean('all')) {
                $tournaments = $query->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page = (int) $request->get('page', 1);

                // ==========================
                // HYBRID RECOMMENDATION LOGIC
                // ==========================
                $recommended = collect();
                $fallback = collect();

                if ($userTagNames->isNotEmpty()) {
                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : Applying recommendation logic for user with tags", $userTagNames->toArray());

                    // Clone for recommendations
                    $recommendationQuery = clone $query;
                    $this->recommendationService->apply($recommendationQuery, 'tournaments', $userTagNames->all());

                    // Fetch recommended tournaments for current page
                    $recommended = $recommendationQuery
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    $remainingSlots = $perPage - $recommended->count();

                    if ($remainingSlots > 0) {
                        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Filling remaining slots with fallback tournaments. Remaining: {$remainingSlots}");

                        // Fallback (non-recommended)
                        $fallback = (clone $query)
                            ->whereNotIn('id', $recommended->pluck('id'))
                            ->orderByDesc('created_at')
                            ->skip(($page - 1) * $perPage)
                            ->take($remainingSlots)
                            ->get();
                    }
                } else {
                    // Default fallback-only listing
                    $query->orderByDesc('created_at');
                    $fallback = $query
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : No recommendations available, fallback only mode");
                }

                // Merge both sets (recommended first)
                $merged = $recommended->merge($fallback);

                // Maintain pagination structure
                $total = $query->count();
                $tournaments = new \Illuminate\Pagination\LengthAwarePaginator(
                    $merged,
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );
            }

            $collection = $tournaments instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $tournaments->getCollection()
                : $tournaments;

            // Get all tournament IDs
            $tournamentIds = $collection->pluck('id')->toArray();

            // Get teams participated counts for all tournaments in one query
            $teamsCounts = [];
            if (!empty($tournamentIds)) {
                $teamsCounts = TeamsTournamentRegistration::whereIn('tournament_id', $tournamentIds)
                    ->selectRaw('tournament_id, COUNT(*) as count')
                    ->groupBy('tournament_id')
                    ->pluck('count', 'tournament_id')
                    ->toArray();
            }

            $collection->each(function ($tournament) use ($user, $teamsCounts) {
                if ($user && $user->hasRole(Role::USER)) {
                    DbHelper::logAndIncrement($tournament, 'list_view', $user->id);
                }

                foreach ($tournament->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                // Add teams_participated_count to tournament
                $tournament->setAttribute('teams_participated_count', $teamsCounts[$tournament->id] ?? 0);

                // Add date fields and calculated status
                $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
                $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
                $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
                $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

                $this->applyTournamentTranslations($tournament);
            });

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting index - returning tournaments");
            return ApiResponse::success($tournaments, $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // List only solo tournaments (not for teams) with pagination + search
    public function indexSolo(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering indexSolo");
        try {
            // Validate params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:tournament_statuses,id',
                'category_id' => 'sometimes|uuid|exists:tournament_bracket_types,id',
                'all' => 'sometimes|boolean',
                'is_featured' => 'sometimes|boolean',
                'date' => 'sometimes|date|date_format:Y-m-d',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Validation successful for indexSolo request.");

            $query = Tournament::with([
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags'
            ]);

            // Only show tournaments that are NOT for teams (solo tournaments)
            $query->where(function ($q) {
                $q->where('is_for_teams', false)
                    ->orWhereNull('is_for_teams');
            });

            // 1. Get the authenticated user from the request.
            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            if ($user) {
                $user->loadMissing('roles');
            }

            $userTagNames = collect();
            if (
                $this->shouldApplyTagRecommendationsToListing()
                && $user
                && $user->hasRole(Role::USER)
                && !$request->has('is_featured')
            ) {
                // 2. If user is logged in, fetch their saved tag names.
                $userTagNames = $user->tags()->pluck('name');
            }

            // Apply filters
            $this->applyFilters($query, $request);
            if ($this->shouldApplyPublicSoloListingVisibilityFilter()) {
                // Public listing: only show live + upcoming tournaments
                $this->applyLiveAndUpcomingFilter($query);
            }

            // Filter by start_date if date parameter is provided
            if ($request->filled('date')) {
                $filterDate = \Carbon\Carbon::parse($request->get('date'))->startOfDay();
                $query->whereDate('start_date', $filterDate->format('Y-m-d'));
                Log::debug(__METHOD__ . "(" . __LINE__ . ") : Filtering by start_date: " . $filterDate->format('Y-m-d'));
            }

            if ($request->boolean('all')) {
                $tournaments = $query->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page = (int) $request->get('page', 1);

                // ==========================
                // HYBRID RECOMMENDATION LOGIC
                // ==========================
                $recommended = collect();
                $fallback = collect();

                if ($userTagNames->isNotEmpty()) {
                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : Applying recommendation logic for user with tags", $userTagNames->toArray());

                    // Clone for recommendations
                    $recommendationQuery = clone $query;
                    $this->recommendationService->apply($recommendationQuery, 'tournaments', $userTagNames->all());

                    // Fetch recommended tournaments for current page
                    $recommended = $recommendationQuery
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    $remainingSlots = $perPage - $recommended->count();

                    if ($remainingSlots > 0) {
                        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Filling remaining slots with fallback tournaments. Remaining: {$remainingSlots}");

                        // Fallback (non-recommended)
                        $fallback = (clone $query)
                            ->whereNotIn('id', $recommended->pluck('id'))
                            ->orderByDesc('created_at')
                            ->skip(($page - 1) * $perPage)
                            ->take($remainingSlots)
                            ->get();
                    }
                } else {
                    // Default fallback-only listing
                    $query->orderByDesc('created_at');
                    $fallback = $query
                        ->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get();

                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : No recommendations available, fallback only mode");
                }

                // Merge both sets (recommended first)
                $merged = $recommended->merge($fallback);

                // Maintain pagination structure
                $total = $query->count();
                $tournaments = new \Illuminate\Pagination\LengthAwarePaginator(
                    $merged,
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );
            }

            $collection = $tournaments instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $tournaments->getCollection()
                : $tournaments;

            // Get all tournament IDs
            $tournamentIds = $collection->pluck('id')->toArray();

            // Get teams participated counts for all tournaments in one query
            $teamsCounts = [];
            if (!empty($tournamentIds)) {
                $teamsCounts = TeamsTournamentRegistration::whereIn('tournament_id', $tournamentIds)
                    ->selectRaw('tournament_id, COUNT(*) as count')
                    ->groupBy('tournament_id')
                    ->pluck('count', 'tournament_id')
                    ->toArray();
            }

            $collection->each(function ($tournament) use ($user, $teamsCounts) {
                if ($user && $user->hasRole(Role::USER)) {
                    DbHelper::logAndIncrement($tournament, 'list_view', $user->id);
                }

                foreach ($tournament->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                // Add teams_participated_count to tournament
                $tournament->setAttribute('teams_participated_count', $teamsCounts[$tournament->id] ?? 0);

                // Add date fields and calculated status
                $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
                $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
                $tournament->setAttribute('registration_start_date', $tournament->registration_start_date?->format('Y-m-d'));
                $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
                $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

                $this->applyTournamentTranslations($tournament);
            });

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting indexSolo - returning solo tournaments");
            return ApiResponse::success($tournaments, $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // Get created tournaments for teams (same response format as index)
    public function getCreatedTournamentsForTeams(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering getCreatedTournamentsForTeams");
        try {
            // Validate params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status_id' => 'sometimes|uuid|exists:tournament_statuses,id',
                'category_id' => 'sometimes|uuid|exists:tournament_bracket_types,id',
                'all' => 'sometimes|boolean',
                'is_featured' => 'sometimes|boolean',
                'date' => 'sometimes|date|date_format:Y-m-d',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Validation successful for created tournaments list request.");

            $query = Tournament::with([
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'tournament_status'
            ])->where('is_for_teams', true);

            // 1. Get the authenticated user from the request.
            $user = auth('sanctum')->user() ?? null;
            if ($user) {
                $user->loadMissing('roles');
            }

            // Apply filters
            $this->applyFilters($query, $request);
            // Public listing: only show live + upcoming tournaments.
            // This also excludes rows that have no relevant date fields at all.
            $this->applyLiveAndUpcomingFilter($query);

            // Filter by start_date if date parameter is provided
            if ($request->filled('date')) {
                $filterDate = \Carbon\Carbon::parse($request->get('date'))->startOfDay();
                $query->whereDate('start_date', $filterDate->format('Y-m-d'));
                Log::debug(__METHOD__ . "(" . __LINE__ . ") : Filtering by start_date: " . $filterDate->format('Y-m-d'));
            }

            if ($request->boolean('all')) {
                $tournaments = $query->get();
            } else {
                $perPage = (int) $request->get('per_page', 20);
                $page = (int) $request->get('page', 1);

                // Order by created_at descending
                $query->orderByDesc('created_at');

                $total = $query->count();
                $tournaments = new \Illuminate\Pagination\LengthAwarePaginator(
                    $query->skip(($page - 1) * $perPage)
                        ->take($perPage)
                        ->get(),
                    $total,
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );
            }

            $collection = $tournaments instanceof \Illuminate\Pagination\LengthAwarePaginator
                ? $tournaments->getCollection()
                : $tournaments;

            // Get all tournament IDs
            $tournamentIds = $collection->pluck('id')->toArray();

            // Get teams participated counts for all tournaments in one query
            $teamsCounts = [];
            if (!empty($tournamentIds)) {
                $teamsCounts = TeamsTournamentRegistration::whereIn('tournament_id', $tournamentIds)
                    ->selectRaw('tournament_id, COUNT(*) as count')
                    ->groupBy('tournament_id')
                    ->pluck('count', 'tournament_id')
                    ->toArray();
            }

            $collection->each(function ($tournament) use ($user, $teamsCounts) {
                if ($user && $user->hasRole(Role::USER)) {
                    DbHelper::logAndIncrement($tournament, 'list_view', $user->id);
                }

                foreach ($tournament->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                // Add teams_participated_count to tournament
                $tournament->setAttribute('teams_participated_count', $teamsCounts[$tournament->id] ?? 0);

                // Add date fields and calculated status
                $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
                $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
                $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
                $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

                $this->applyTournamentTranslations($tournament);
            });

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting getCreatedTournamentsForTeams - returning tournaments");
            return ApiResponse::success($tournaments, $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get up to 10 most recent upcoming tournaments per segment (solo / teams).
     * Query param: type = solo|teams (optional). If absent, returns mixed (both segments).
     * Response: { solo: [...], teams: [...] }, each array up to 10 items.
     */
    public function upcoming(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering upcoming");
        try {
            $request->validate([
                'type' => 'sometimes|string|in:solo,teams',
            ]);

            $type = $request->query('type');
            $now = now();
            $relations = [
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'tournament_status',
            ];

            $solo = collect();
            $teams = collect();

            if (!$type || $type === 'solo') {
                $solo = Tournament::with($relations)
                    ->whereNotNull('start_date')
                    ->where('start_date', '>', $now)
                    ->where(function ($q) {
                        $q->where('is_for_teams', false)->orWhereNull('is_for_teams');
                    })
                    ->orderBy('start_date')
                    ->limit(10)
                    ->get();
            }

            if (!$type || $type === 'teams') {
                $teams = Tournament::with($relations)
                    ->whereNotNull('start_date')
                    ->where('start_date', '>', $now)
                    ->where('is_for_teams', true)
                    ->orderBy('start_date')
                    ->limit(10)
                    ->get();
            }

            $allIds = $solo->pluck('id')->merge($teams->pluck('id'))->unique()->values()->toArray();
            $teamsCounts = [];
            if (!empty($allIds)) {
                $teamsCounts = TeamsTournamentRegistration::whereIn('tournament_id', $allIds)
                    ->selectRaw('tournament_id, COUNT(*) as count')
                    ->groupBy('tournament_id')
                    ->pluck('count', 'tournament_id')
                    ->toArray();
            }

            $enrich = function ($collection) use ($teamsCounts) {
                $collection->each(function ($tournament) use ($teamsCounts) {
                    foreach ($tournament->images as $image) {
                        $image->image_url = $this->generatePresignedUrl($image->image_path);
                    }
                    $tournament->setAttribute('teams_participated_count', $teamsCounts[$tournament->id] ?? 0);
                    $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
                    $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
                    $tournament->setAttribute('registration_start_date', $tournament->registration_start_date?->format('Y-m-d'));
                    $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
                    $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());
                    $this->applyTournamentTranslations($tournament);
                });
            };

            $enrich($solo);
            $enrich($teams);

            $payload = ['solo' => $solo->values()->all(), 'teams' => $teams->values()->all()];
            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting upcoming - type=" . ($type ?? 'mixed') . ", solo=" . $solo->count() . ", teams=" . $teams->count());
            return ApiResponse::success($payload, $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors());
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get related tournaments based on categories and tags
     * Maps categories and tags from a tournament to find related tournaments
     * If not enough found by category, falls back to tags or general list
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function relatedTournaments(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering relatedTournaments");
        try {
            $request->validate([
                'tournament' => 'required|string', // Tournament ID or alias
                'type' => 'sometimes|string|in:solo,teams,team', // solo, teams/team, or mixed if not provided
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
            ]);

            $tournamentIdentifier = $request->get('tournament');
            $type = $request->get('type');
            $perPage = (int) $request->get('per_page', 15);
            $page = (int) $request->get('page', 1);

            // Find the tournament by ID or alias
            $tournament = Tournament::where('id', $tournamentIdentifier)
                ->orWhere('alias', $tournamentIdentifier)
                ->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'),
                    404
                );
            }

            // Get category IDs and tag IDs from the tournament
            $categoryIds = $tournament->categories()->pluck('tournament_bracket_types.id')->toArray();
            $tagIds = $tournament->tags()->pluck('tags.id')->toArray();

            $relations = [
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'tournament_status',
            ];

            // Build query for related tournaments
            $query = Tournament::with($relations)
                ->where('id', '!=', $tournament->id)
                ->whereNull('deleted_at');
            // Public related tournaments: keep only live + upcoming (date-based),
            // so rows with no registration/start/end dates are excluded.
            $this->applyLiveAndUpcomingFilter($query);

            // Apply type filter
            if ($type === 'solo') {
                $query->where(function ($q) {
                    $q->where('is_for_teams', false)->orWhereNull('is_for_teams');
                });
            } elseif ($type === 'teams' || $type === 'team') {
                $query->where('is_for_teams', true);
            }
            // If type is not provided, show mixed (no filter applied)

            // Try to find tournaments by categories first
            $categoryQuery = clone $query;
            if (!empty($categoryIds)) {
                $categoryQuery->whereHas('categories', function ($q) use ($categoryIds) {
                    $q->whereIn('tournament_categories.tournament_bracket_type_id', $categoryIds);
                });
            } else {
                // If no categories, try tags
                if (!empty($tagIds)) {
                    $categoryQuery->whereHas('tags', function ($q) use ($tagIds) {
                        $q->whereIn('tags.id', $tagIds);
                    });
                } else {
                    // If no categories or tags, get tournaments from same game
                    $categoryQuery->where('game_id', $tournament->game_id);
                }
            }

            // Build a full ranked related list first (category -> tag -> general),
            // then apply page/per_page slicing so total/last_page stay accurate.
            $categoryIdsList = (clone $categoryQuery)->pluck('id')->toArray();
            $rankedIds = $categoryIdsList;
            $existingIds = $categoryIdsList;
            $existingIds[] = $tournament->id;

            if (!empty($tagIds) && !empty($categoryIds)) {
                $tagIdsList = (clone $query)
                    ->whereHas('tags', function ($q) use ($tagIds) {
                        $q->whereIn('tags.id', $tagIds);
                    })
                    ->whereNotIn('id', $existingIds)
                    ->pluck('id')
                    ->toArray();

                if (!empty($tagIdsList)) {
                    $rankedIds = array_merge($rankedIds, $tagIdsList);
                    $existingIds = array_merge($existingIds, $tagIdsList);
                }
            }

            $generalIds = (clone $query)
                ->whereNotIn('id', $existingIds)
                ->orderBy('created_at', 'desc')
                ->pluck('id')
                ->toArray();

            if (!empty($generalIds)) {
                $rankedIds = array_merge($rankedIds, $generalIds);
            }

            $rankedIds = array_values(array_unique($rankedIds));
            $totalCount = count($rankedIds);

            $offset = max(0, ($page - 1) * $perPage);
            $pagedIds = array_slice($rankedIds, $offset, $perPage);

            $allTournaments = collect();
            if (!empty($pagedIds)) {
                $allTournaments = Tournament::with($relations)
                    ->whereIn('id', $pagedIds)
                    ->whereNull('deleted_at')
                    ->get()
                    ->sortBy(function ($item) use ($pagedIds) {
                        return array_search($item->id, $pagedIds);
                    })
                    ->values();
            }

            // Enrich tournaments with additional data
            $enrichedTournaments = $allTournaments->take($perPage)->map(function ($relatedTournament) {
                // Apply translations
                $this->applyTournamentTranslations($relatedTournament);

                // Generate image URLs
                foreach ($relatedTournament->images as $image) {
                    $image->image_url = $this->generatePresignedUrl($image->image_path);
                }

                // Get primary image
                $primaryImage = $relatedTournament->images->where('is_primary', true)->first()
                    ?: $relatedTournament->images->first();

                // Get participant counts
                $playersCount = 0;
                $teamsCount = 0;
                if ($relatedTournament->is_for_teams) {
                    $teamsCount = TeamsTournamentRegistration::where('tournament_id', $relatedTournament->id)
                        ->count();
                } else {
                    $playersCount = SoloTournamentRegistration::where('tournament_id', $relatedTournament->id)
                        ->count();
                }

                return [
                    'id' => $relatedTournament->id,
                    'alias' => $relatedTournament->alias,
                    'name' => $relatedTournament->name,
                    'tagline' => $relatedTournament->tagline,
                    'description' => $relatedTournament->description,
                    'prize' => $relatedTournament->prize,
                    'prize_pool' => $relatedTournament->prize,
                    'currency' => $relatedTournament->currency,
                    'start_date' => $relatedTournament->start_date?->format('Y-m-d'),
                    'end_date' => $relatedTournament->end_date?->format('Y-m-d'),
                    'registration_start_date' => $relatedTournament->registration_start_date?->format('Y-m-d'),
                    'registration_end_date' => $relatedTournament->registration_end_date?->format('Y-m-d'),
                    'calculated_status' => $relatedTournament->getCalculatedStatus(),
                    'is_for_teams' => $relatedTournament->is_for_teams,
                    'players_count' => $playersCount,
                    'teams_participated_count' => $teamsCount,
                    'max_players' => $relatedTournament->is_for_teams ? null : $relatedTournament->max_teams,
                    'max_teams' => $relatedTournament->is_for_teams ? $relatedTournament->max_teams : null,
                    'organizer_name' => $relatedTournament->organizer_name,
                    'organizer_avatar_url' => $relatedTournament->organizer_avatar
                        ? $this->generatePresignedUrl($relatedTournament->organizer_avatar)
                        : null,
                    'images' => $relatedTournament->images->map(function ($img) {
                        return [
                            'id' => $img->id,
                            'image_url' => $img->image_url,
                            'is_primary' => $img->is_primary,
                        ];
                    })->values()->all(),
                    'primary_image_url' => $primaryImage?->image_url,
                    'categories' => $relatedTournament->categories->map(function ($cat) {
                        return [
                            'id' => $cat->id,
                            'name' => $cat->name,
                            'display_name' => $cat->display_name,
                        ];
                    })->values()->all(),
                    'tags' => $relatedTournament->tags->map(function ($tag) {
                        return [
                            'id' => $tag->id,
                            'name' => $tag->name,
                        ];
                    })->values()->all(),
                    'game' => $relatedTournament->game ? [
                        'id' => $relatedTournament->game->id,
                        'title' => $relatedTournament->game->title ?? $relatedTournament->game->name ?? null,
                    ] : null,
                    'tournament_status' => $relatedTournament->tournament_status ? [
                        'id' => $relatedTournament->tournament_status->id,
                        'name' => $relatedTournament->tournament_status->name,
                        'display_name' => $relatedTournament->tournament_status->display_name,
                    ] : null,
                ];
            });

            $response = [
                'data' => $enrichedTournaments->values()->all(),
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalCount,
                'last_page' => (int) ceil($totalCount / $perPage),
                'from' => $totalCount > 0 ? (($page - 1) * $perPage) + 1 : null,
                'to' => min($page * $perPage, $totalCount),
            ];

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting relatedTournaments - found " . count($enrichedTournaments) . " tournaments");
            return ApiResponse::success(
                $response,
                $this->translationService->getTranslationForApiResponse('related_tournaments_fetched', 'messages') ?? 'Related tournaments fetched successfully'
            );
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    private function applyFilters($query, Request $request)
    {
        if ($request->filled('search')) {
            TranslationHelper::applySearch($query, $request->get('search'), ['name', 'alias', 'tagline'], 'translations', [
                'game' => ['title']
            ]);
        }

        // Status filter
        if ($request->filled('status_id')) {
            $query->where('tournament_status_id', $request->get('status_id'));
        }

        // Category filter
        if ($request->filled('category_id')) {
            $categoryId = $request->get('category_id');
            $query->whereHas('categories', function ($q) use ($categoryId) {
                $q->where('tournament_categories.tournament_bracket_type_id', $categoryId);
            });
        }

        // Featured filter
        if ($request->has('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured') ? 1 : 0);
        }

        // Solo vs team tournaments (same semantics as getTournamentsByDate / is_for_teams)
        $tournamentType = $request->get('tournament_type') ?: $request->get('type');
        if ($tournamentType === 'solo') {
            $query->where(function ($q) {
                $q->where('is_for_teams', false)
                    ->orWhereNull('is_for_teams');
            });
        } elseif ($tournamentType === 'teams' || $tournamentType === 'team') {
            $query->where('is_for_teams', true);
        }
    }

    /**
     * Keep only live + upcoming tournaments for public listing endpoints.
     * Live: start_date <= now and (end_date is null or end_date >= now)
     * Upcoming: registration not started yet OR starts in future OR registration still open.
     */
    private function applyLiveAndUpcomingFilter($query): void
    {
        $now = now();

        $query->where(function ($outer) use ($now) {
            // Live tournaments
            $outer->where(function ($live) use ($now) {
                $live->whereNotNull('start_date')
                    ->where('start_date', '<=', $now)
                    ->where(function ($end) use ($now) {
                        $end->whereNull('end_date')
                            ->orWhere('end_date', '>=', $now);
                    });
            })
                // Upcoming tournaments
                ->orWhere(function ($upcoming) use ($now) {
                    $upcoming->where(function ($q) use ($now) {
                        $q->where(function ($regNotStarted) use ($now) {
                            $regNotStarted->whereNotNull('registration_start_date')
                                ->where('registration_start_date', '>', $now);
                        })->orWhere(function ($startsLater) use ($now) {
                            $startsLater->whereNotNull('start_date')
                                ->where('start_date', '>', $now)
                                // Exclude registration-closed tournaments from upcoming.
                                ->where(function ($regWindow) use ($now) {
                                    $regWindow->whereNull('registration_end_date')
                                        ->orWhere('registration_end_date', '>', $now);
                                });
                        })->orWhere(function ($regStillOpen) use ($now) {
                            $regStillOpen->whereNotNull('registration_end_date')
                                ->where('registration_end_date', '>', $now);
                        });
                    });
                });
        });
    }

    private function applyTournamentTranslations($tournament)
    {
        // Applies translations for name, alias, tagline, description, etc. (Tournament $translatable)
        $tournament->applyTranslations();
        $relations = ['images', 'rules', 'categories', 'registrationSteps', 'formats', 'faqs'];

        foreach ($relations as $relation) {
            $tournament->$relation?->each->applyTranslations();
        }
        $tournament->game?->applyTranslations();
        $tournament->tournament_status?->applyTranslations();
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

    // Show tournament details
    public function show($id, Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering show for id {$id}");
        try {
            $tournament = Tournament::with([
                'translations',
                'images.translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'prizeBreakups'
            ])->findOrFail($id);

            $user = $request->user('sanctum');
            if ($user) {
                $user->loadMissing('roles');
            }
            // Increment the detail_view column once per user
            if ($user && $user->hasRole(Role::USER)) {
                DbHelper::logAndIncrement($tournament, 'detail_view', $user->id);
            }

            // If organizer avatar exists, generate temporary URL
            if (!empty($tournament->organizer_avatar)) {
                $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl($tournament->organizer_avatar, config('app.aws_temp_url_expires'));
            }

            // Add presigned URLs for images
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning("Temp URL generation failed for image {$image->id}: " . $e->getMessage());
                    $image->image_url = null;
                }
            }

            // Expose prize breakups as snake_case for API consumers (admin expects prize_breakups)
            $tournament->setAttribute('prize_breakups', $tournament->prizeBreakups ?? []);

            // Add date fields and calculated status
            $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
            $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
            $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
            $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());
            $tournament->setAttribute('translated_languages', $tournament->getAvailableTranslationLocales());

            $locale = $this->getRequestLocale($request);
            $data = TranslationHelper::applyToModels($tournament, $locale);
            $data->setAttribute('translated_languages', $tournament->getAvailableTranslationLocales());

            if (isset($data->registrationSteps)) {
                $data->registration_steps = $data->registrationSteps;
                unset($data->registrationSteps);
            }
            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting show - returning tournament");
            return ApiResponse::success($data, $this->translationService->getTranslationForApiResponse('tournament_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found: {$id}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get solo tournament details with player count
     * Returns comprehensive tournament details including player count, prize pool, rules, and related tournaments
     * 
     * @param string $id Tournament ID
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function showSoloDetails($id, Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering showSoloDetails for id {$id}");
        try {
            $tournamentQuery = Tournament::with([
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'tournament_status.translations',
                'prizeBreakups'
            ])
                ->where(function ($q) {
                    $q->where('is_for_teams', false)
                        ->orWhereNull('is_for_teams');
                });

            $this->applyTournamentIdentifierFilter($tournamentQuery, $id);

            $tournament = $tournamentQuery->firstOrFail();

            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            if ($user) {
                $user->loadMissing('roles');
            }

            // Increment the detail_view column once per user
            if ($user && $user->hasRole(Role::USER)) {
                DbHelper::logAndIncrement($tournament, 'detail_view', $user->id);
            }

            // If organizer avatar exists, generate temporary URL
            if (!empty($tournament->organizer_avatar)) {
                $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl($tournament->organizer_avatar, config('app.aws_temp_url_expires'));
            }

            // Add presigned URLs for images
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning("Temp URL generation failed for image {$image->id}: " . $e->getMessage());
                    $image->image_url = null;
                }
            }

            // Apply translations BEFORE swapping (BlogController pattern - no TranslationHelper)
            $this->applyTournamentTranslations($tournament);

            if (isset($tournament->registrationSteps)) {
                $tournament->registration_steps = $tournament->registrationSteps;
                unset($tournament->registrationSteps);
            }

            $tournament->setAttribute('prize_breakups', $tournament->prizeBreakups ?? []);

            // Add date fields and calculated status
            $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
            $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
            $tournament->setAttribute('registration_start_date', $tournament->registration_start_date?->format('Y-m-d'));
            $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
            $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

            // Player count for solo tournaments (placeholder for now - can be enhanced later)
            $tournament->setAttribute('players_count', 0);
            $tournament->setAttribute('max_players', $tournament->max_teams ?? null);

            // Format prize pool
            $prizePool = $tournament->prize_summary ?? $tournament->prize ?? null;
            if ($tournament->currency && $tournament->prize) {
                $prizePool = ($tournament->currency === 'USD' ? '$' : '') . $tournament->prize;
            }
            $tournament->setAttribute('prize_pool', $prizePool);
            $tournament->setAttribute('prize_distribution', $tournament->prize_summary ?? null);

            // Get related tournaments (based on tags and categories)
            $relatedTournaments = $this->getRelatedTournaments($tournament, 5, true);
            $tournament->setAttribute('related_tournaments', $relatedTournaments);

            // Follower count (placeholder - can be enhanced if follower system exists)
            $tournament->setAttribute('followers_count', 0);

            // Waitlist info (placeholder - can be enhanced if waitlist system exists)
            $tournament->setAttribute('waitlist_enabled', false);
            $tournament->setAttribute('waitlist_count', 0);

            // Check if logged-in user is registered in this tournament
            $isRegistered = false;
            if ($user?->id) {
                $existingRegistration = SoloTournamentRegistration::where('user_id', $user->id)
                    ->where('tournament_id', $tournament->id)
                    ->exists();
                $isRegistered = $existingRegistration;
            }
            $tournament->setAttribute('is_registered', $isRegistered);

            // Set view_join_button flag - only true when status is "Registration Open"
            $calculatedStatus = $tournament->getCalculatedStatus();
            $viewJoinButton = ($calculatedStatus === TournamentStatusConstant::REGISTRATION_OPEN);
            $tournament->setAttribute('view_join_button', $viewJoinButton);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting showSoloDetails - returning tournament");
            return ApiResponse::success($tournament, $this->translationService->getTranslationForApiResponse('tournament_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found: {$id}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get teams tournament details with teams count
     * Returns comprehensive tournament details including teams count, prize pool, rules, and related tournaments
     * 
     * @param string $id Tournament ID
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function showTeamsDetails($id, Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering showTeamsDetails for id {$id}");
        try {
            $tournamentQuery = Tournament::with([
                'translations',
                'images.translations',
                'rules.translations',
                'game.translations',
                'categories.translations',
                'registrationSteps.translations',
                'formats.translations',
                'faqs.translations',
                'tags',
                'tournament_status.translations',
                'prizeBreakups'
            ])
                ->where('is_for_teams', true);

            $this->applyTournamentIdentifierFilter($tournamentQuery, $id);

            $tournament = $tournamentQuery->firstOrFail();

            $user = $request->user('sanctum');
            if ($user) {
                $user->loadMissing('roles');
            }

            // Increment the detail_view column once per user
            if ($user && $user->hasRole(Role::USER)) {
                DbHelper::logAndIncrement($tournament, 'detail_view', $user->id);
            }

            // If organizer avatar exists, generate temporary URL
            if (!empty($tournament->organizer_avatar)) {
                $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl($tournament->organizer_avatar, config('app.aws_temp_url_expires'));
            }

            // Add presigned URLs for images
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    Log::warning("Temp URL generation failed for image {$image->id}: " . $e->getMessage());
                    $image->image_url = null;
                }
            }

            // Apply translations BEFORE swapping (BlogController pattern - no TranslationHelper)
            $this->applyTournamentTranslations($tournament);

            if (isset($tournament->registrationSteps)) {
                $tournament->registration_steps = $tournament->registrationSteps;
                unset($tournament->registrationSteps);
            }

            $tournament->setAttribute('prize_breakups', $tournament->prizeBreakups ?? []);

            // Add date fields and calculated status
            $tournament->setAttribute('start_date', $tournament->start_date?->format('Y-m-d'));
            $tournament->setAttribute('end_date', $tournament->end_date?->format('Y-m-d'));
            $tournament->setAttribute('registration_start_date', $tournament->registration_start_date?->format('Y-m-d'));
            $tournament->setAttribute('registration_end_date', $tournament->registration_end_date?->format('Y-m-d'));
            $tournament->setAttribute('calculated_status', $tournament->getCalculatedStatus());

            // Get teams count
            $teamsCount = TeamsTournamentRegistration::where('tournament_id', $tournament->id)->count();
            $tournament->setAttribute('teams_participated_count', $teamsCount);
            $tournament->setAttribute('max_teams', $tournament->max_teams ?? null);
            $tournament->setAttribute('available_slots', ($tournament->max_teams ?? 0) - $teamsCount);

            // Format prize pool
            $prizePool = $tournament->prize_summary ?? $tournament->prize ?? null;
            if ($tournament->currency && $tournament->prize) {
                $prizePool = ($tournament->currency === 'USD' ? '$' : '') . $tournament->prize;
            }
            $tournament->setAttribute('prize_pool', $prizePool);
            $tournament->setAttribute('prize_distribution', $tournament->prize_summary ?? null);

            // Get related tournaments (based on tags and categories)
            $relatedTournaments = $this->getRelatedTournaments($tournament, 5, false);
            $tournament->setAttribute('related_tournaments', $relatedTournaments);

            // Follower count (placeholder - can be enhanced if follower system exists)
            $tournament->setAttribute('followers_count', 0);

            // Waitlist info (placeholder - can be enhanced if waitlist system exists)
            $waitlistEnabled = $tournament->max_teams && $teamsCount >= $tournament->max_teams;
            $tournament->setAttribute('waitlist_enabled', $waitlistEnabled);
            $tournament->setAttribute('waitlist_count', 0); // Can be enhanced later

            // Set view_join_button flag - only true when status is "Registration Open"
            $calculatedStatus = $tournament->getCalculatedStatus();
            $viewJoinButton = ($calculatedStatus === TournamentStatusConstant::REGISTRATION_OPEN);
            $tournament->setAttribute('view_join_button', $viewJoinButton);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting showTeamsDetails - returning tournament");
            return ApiResponse::success($tournament, $this->translationService->getTranslationForApiResponse('tournament_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found: {$id}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get participants (teams with managers and approved members) for a teams tournament
     *
     * @param string $id Tournament ID or slug/alias
     * @return \Illuminate\Http\JsonResponse
     */
    public function teamsParticipants($id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering teamsParticipants for id {$id}");
        try {
            $tournamentQuery = Tournament::query()->where('is_for_teams', true);
            $this->applyTournamentIdentifierFilter($tournamentQuery, $id);
            $tournament = $tournamentQuery->firstOrFail();

            $registrations = TeamsTournamentRegistration::with([
                'team' => function ($teamQuery) {
                    $teamQuery->with([
                        'managers:id,name,username,avatar',
                        'members' => function ($memberQuery) {
                            $memberQuery
                                ->where(function ($q) {
                                    $q->where('is_admin_approved', true)
                                        ->orWhere('is_manager_approved', true);
                                })
                                ->with(['user:id,name,username,avatar']);
                        },
                    ]);
                },
            ])
                ->where('tournament_id', $tournament->id)
                ->get();

            $teams = $registrations->map(function ($registration) {
                $team = $registration->team;
                if (!$team) {
                    return null;
                }

                $managers = collect($team->managers ?? [])->map(function ($manager) {
                    return [
                        'id' => $manager->id,
                        'name' => $manager->name,
                        'username' => $manager->username,
                        'avatar_url' => $this->generatePresignedUrl($manager->avatar),
                    ];
                })->values();

                $members = collect($team->members ?? [])->map(function ($member) {
                    $user = $member->user;
                    return [
                        'id' => $user?->id,
                        'name' => $user?->name,
                        'username' => $user?->username,
                        'avatar_url' => $this->generatePresignedUrl($user?->avatar),
                    ];
                })->filter(fn($member) => $member['id'])->values();

                $managerCount = $managers->count();
                $memberCount = $members->count();

                return [
                    'team_id' => $team->id,
                    'team_name' => $team->team_name,
                    'team_slug' => $team->slug,
                    'team_icon_url' => $this->generatePresignedUrl($team->icon),
                    'manager_count' => $managerCount,
                    'member_count' => $memberCount,
                    'total_participants' => $managerCount + $memberCount,
                    'managers' => $managers,
                    'members' => $members,
                ];
            })->filter()->values();

            $response = [
                'tournament_id' => $tournament->id,
                'tournament_name' => $tournament->name,
                'teams_count' => $teams->count(),
                'total_participants' => $teams->sum('total_participants'),
                'teams' => $teams,
            ];

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting teamsParticipants");
            return ApiResponse::success(
                $response,
                $this->translationService->getTranslationForApiResponse('tournament_details_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found: {$id}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get tournament stats by ID or alias/slug.
     * Returns: joined count (people/teams), entry fee, is_free, is_re_entry_allowed,
     * is_entry_limited, team_size, max_teams, reward type, dates, registration timeframe, prize.
     *
     * @param string $identifier Tournament ID (UUID) or alias/slug
     * @return \Illuminate\Http\JsonResponse
     */
    public function tournamentStats(string $identifier)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering tournamentStats for identifier {$identifier}");
        try {
            $query = Tournament::with('rewardType');
            $this->applyTournamentIdentifierFilter($query, $identifier);
            $tournament = $query->firstOrFail();

            $isSolo = !$tournament->is_for_teams;

            $totalJoinedPeople = null;
            $totalJoinedTeams = null;
            if ($isSolo) {
                $totalJoinedPeople = SoloTournamentRegistration::where('tournament_id', $tournament->id)->count();
            } else {
                $totalJoinedTeams = TeamsTournamentRegistration::where('tournament_id', $tournament->id)->count();
            }

            $registrationTimeFrame = null;
            if ($tournament->registration_start_date && $tournament->registration_end_date) {
                $start = $tournament->registration_start_date->format('j/M/Y');
                $end = $tournament->registration_end_date->format('j/M/Y');
                $registrationTimeFrame = "{$start} - {$end}";
            } elseif ($tournament->registration_end_date) {
                $registrationTimeFrame = $tournament->registration_end_date->format('j/M/Y');
            }

            $rewardType = null;
            if ($tournament->rewardType) {
                $rewardType = $tournament->rewardType->display_name ?? $tournament->rewardType->name;
            }

            $stats = [
                'tournament_id' => $tournament->id,
                'tournament_alias' => $tournament->alias,
                'is_solo' => $isSolo,
                'total_joined_people' => $totalJoinedPeople,
                'total_joined_teams' => $totalJoinedTeams,
                'entry_fee' => $tournament->entry_fee !== null ? (float) $tournament->entry_fee : null,
                'is_free' => (bool) $tournament->is_free,
                'is_re_entry_allowed' => (bool) $tournament->is_re_entry_allowed,
                'is_entry_limited' => (bool) $tournament->is_entry_limited,
                'team_size' => $tournament->team_size !== null && $tournament->team_size !== '' ? (int) $tournament->team_size : null,
                'max_teams' => $tournament->max_teams !== null && $tournament->max_teams !== '' ? (int) $tournament->max_teams : null,
                'reward_type' => $rewardType,
                'start_date' => $tournament->start_date?->format('Y-m-d'),
                'end_date' => $tournament->end_date?->format('Y-m-d'),
                'registration_time_frame' => $registrationTimeFrame,
                'prize' => $tournament->prize,
            ];

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting tournamentStats");
            return ApiResponse::success($stats, $this->translationService->getTranslationForApiResponse('tournament_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found: {$identifier}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get related tournaments based on tags and categories
     * 
     * @param Tournament $tournament
     * @param int $limit
     * @param bool $soloOnly
     * @return array
     */
    private function getRelatedTournaments(Tournament $tournament, int $limit = 5, bool $soloOnly = false): array
    {
        try {
            $query = Tournament::with([
                'game:id,title',
                'game.translations',
                'tournament_status:id,name',
                'images:id,tournament_id,image_path,is_primary',
                'images.translations'
            ])
                ->where('id', '!=', $tournament->id)
                ->whereNull('deleted_at');

            // Filter by solo or teams
            if ($soloOnly) {
                $query->where(function ($q) {
                    $q->where('is_for_teams', false)
                        ->orWhereNull('is_for_teams');
                });
            } else {
                $query->where('is_for_teams', true);
            }

            // Get tag IDs from current tournament
            $tagIds = $tournament->tags()->pluck('tags.id')->toArray();

            // Get category IDs from current tournament
            $categoryIds = $tournament->categories()->pluck('tournament_bracket_types.id')->toArray();

            // Find related tournaments by tags or categories
            if (!empty($tagIds) || !empty($categoryIds)) {
                $query->where(function ($q) use ($tagIds, $categoryIds) {
                    if (!empty($tagIds)) {
                        $q->whereHas('tags', function ($tagQuery) use ($tagIds) {
                            $tagQuery->whereIn('tags.id', $tagIds);
                        });
                    }
                    if (!empty($categoryIds)) {
                        $q->orWhereHas('categories', function ($catQuery) use ($categoryIds) {
                            $catQuery->whereIn('tournament_bracket_types.id', $categoryIds);
                        });
                    }
                });
            } else {
                // If no tags/categories, get tournaments from same game
                $query->where('game_id', $tournament->game_id);
            }

            $relatedTournaments = $query->limit($limit)->get();

            return $relatedTournaments->map(function ($relatedTournament) {
                $relatedTournament->applyTranslations();
                $relatedTournament->game?->applyTranslations();

                // Get primary image URL
                $imageUrl = null;
                if ($relatedTournament->images && $relatedTournament->images->isNotEmpty()) {
                    $primaryImage = $relatedTournament->images->where('is_primary', true)->first()
                        ?: $relatedTournament->images->first();
                    if ($primaryImage) {
                        try {
                            $imageUrl = $this->storage->presignedDownloadUrl(
                                $primaryImage->image_path,
                                config('app.aws_temp_url_expires')
                            );
                        } catch (\Throwable $e) {
                            Log::warning("Failed to generate presigned URL for related tournament image: " . $e->getMessage());
                        }
                    }
                }

                return [
                    'id' => $relatedTournament->id,
                    'name' => $relatedTournament->name ?? null,
                    'alias' => $relatedTournament->alias ?? null,
                    'tagline' => $relatedTournament->tagline ?? null,
                    'status' => $relatedTournament->getCalculatedStatus(),
                    'game' => $relatedTournament->game ? [
                        'id' => $relatedTournament->game->id,
                        'name' => $relatedTournament->game->title ?? $relatedTournament->game->name ?? null,
                    ] : null,
                    'image_url' => $imageUrl,
                    'start_date' => $relatedTournament->start_date?->format('Y-m-d'),
                    'end_date' => $relatedTournament->end_date?->format('Y-m-d'),
                ];
            })->toArray();
        } catch (\Exception $e) {
            Log::warning("Failed to get related tournaments: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Apply ID or alias/slug filter to a tournament query
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $identifier
     * @return void
     */
    private function applyTournamentIdentifierFilter($query, string $identifier): void
    {
        if (Str::isUuid($identifier)) {
            $query->where('id', $identifier);
        } else {
            $query->where(function ($q) use ($identifier) {
                $q->where('alias', $identifier)
                    ->orWhere('name', $identifier);
            });
        }
    }

    /**
     * Get tournaments grouped by start date for a specific year
     * Returns tournaments grouped by their start_date showing which tournaments start on which date
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTournamentsByDate(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering getTournamentsByDate");
        try {
            // Validate parameters
            $request->validate([
                'year' => 'sometimes|integer|min:2000|max:2100',
                'tournament_type' => 'sometimes|string|in:solo,team,teams',
                'type' => 'sometimes|string|in:solo,team,teams',
            ]);

            // Get year from request or use current year
            $year = $request->get('year', now()->year);
            // Accept either 'tournament_type' or 'type' parameter
            $tournamentType = $request->get('tournament_type') ?: $request->get('type');

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Processing tournaments for year {$year}" . ($tournamentType ? " with type: {$tournamentType}" : ""));

            // Get start and end dates for the year
            $yearStart = \Carbon\Carbon::create($year, 1, 1)->startOfDay();
            $yearEnd = \Carbon\Carbon::create($year, 12, 31)->endOfDay();

            // Build query for tournaments that have a start_date within this year
            $query = Tournament::with([
                'game:id,title',
                'game.translations',
                'tournament_status:id,name',
                'images:id,tournament_id,image_path,is_primary'
            ])
                ->whereNull('deleted_at')
                ->whereNotNull('start_date')
                ->whereBetween('start_date', [$yearStart, $yearEnd]);

            // Filter by tournament type if provided
            if ($tournamentType === 'solo') {
                // Solo tournaments: is_for_teams = false or null
                $query->where(function ($q) {
                    $q->where('is_for_teams', false)
                        ->orWhereNull('is_for_teams');
                });
            } elseif ($tournamentType === 'teams' || $tournamentType === 'team') {
                // Team tournaments: is_for_teams = true
                $query->where('is_for_teams', true);
            }

            $tournaments = $query->get();

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Found {$tournaments->count()} tournaments for year {$year}");

            // Initialize result structure - group by start_date
            $result = [];

            // Group tournaments by their start_date
            foreach ($tournaments as $tournament) {
                // Apply translations
                $tournament->applyTranslations();
                $tournament->game?->applyTranslations();

                // Get start_date as string key
                $startDateKey = $tournament->start_date->format('Y-m-d');

                // Get primary image URL
                $imageUrl = null;
                if ($tournament->images && $tournament->images->isNotEmpty()) {
                    $primaryImage = $tournament->images->where('is_primary', true)->first()
                        ?: $tournament->images->first();
                    if ($primaryImage) {
                        try {
                            $imageUrl = $this->storage->presignedDownloadUrl(
                                $primaryImage->image_path,
                                config('app.aws_temp_url_expires')
                            );
                        } catch (\Throwable $e) {
                            Log::warning("Failed to generate presigned URL for tournament image: " . $e->getMessage());
                        }
                    }
                }

                // Get current calculated status
                $status = $tournament->getCalculatedStatus();

                // Initialize array for this date if not exists
                if (!isset($result[$startDateKey])) {
                    $result[$startDateKey] = [];
                }

                // Add tournament to the date group
                $result[$startDateKey][] = [
                    'id' => $tournament->id,
                    'name' => $tournament->name ?? null,
                    'slug' => $tournament->alias ?? null, // slug is same as alias for consistency
                    'tagline' => $tournament->tagline ?? null,
                    'status' => $status,
                    'game' => $tournament->game ? [
                        'id' => $tournament->game->id,
                        'name' => $tournament->game->title ?? $tournament->game->name ?? null,
                    ] : null,
                    'image_url' => $imageUrl,
                    'start_date' => $tournament->start_date->format('Y-m-d'),
                    'end_date' => $tournament->end_date?->format('Y-m-d'),
                    'registration_start_date' => $tournament->registration_start_date?->format('Y-m-d'),
                    'registration_end_date' => $tournament->registration_end_date?->format('Y-m-d'),
                ];
            }

            // Sort dates in ascending order
            ksort($result);

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Exiting getTournamentsByDate - returning date-wise tournaments");
            return ApiResponse::success([
                'year' => (string) $year,
                'tournaments_by_date' => $result,
            ], $this->translationService->getTranslationForApiResponse('tournaments_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('validation_failed', 'messages'), 422, $e->errors());
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Calculate tournament status for a specific date
     * Logic matches getCalculatedStatus but for a specific date instead of now()
     * 
     * Logic:
     * - if checkDate > end_date → Completed
     * - else if checkDate >= start_date → Live
     * - else if checkDate >= reg_end_date → Registration Closed
     * - else if registration_start_date exists and checkDate < reg_start_date → Coming Soon
     * - else if start_date exists and checkDate < start_date → Coming Soon
     * - else if tournament has dates set (end_date or reg_end_date) → Coming Soon
     * - else → Registration Open
     * 
     * @param Tournament $tournament
     * @param \Carbon\Carbon $checkDate
     * @return string|null
     */
    private function calculateStatusForDate(Tournament $tournament, \Carbon\Carbon $checkDate): ?string
    {
        $endDate = $tournament->end_date ? \Carbon\Carbon::parse($tournament->end_date)->endOfDay() : null;
        $startDate = $tournament->start_date ? \Carbon\Carbon::parse($tournament->start_date)->startOfDay() : null;
        $regEndDate = $tournament->registration_end_date ? \Carbon\Carbon::parse($tournament->registration_end_date)->endOfDay() : null;
        $regStartDate = $tournament->registration_start_date ? \Carbon\Carbon::parse($tournament->registration_start_date)->startOfDay() : null;

        // If no dates are set, skip this tournament
        if (!$endDate && !$startDate && !$regEndDate && !$regStartDate) {
            return null;
        }

        // 1. Check if tournament has ended
        if ($endDate && $checkDate->gt($endDate)) {
            return TournamentStatusConstant::COMPLETED;
        }

        // 2. Check if tournament has started (is currently live)
        if ($startDate && $checkDate->gte($startDate)) {
            return TournamentStatusConstant::LIVE;
        }

        // 3. Check if registration has closed
        if ($regEndDate && $checkDate->gte($regEndDate)) {
            return TournamentStatusConstant::REGISTRATION_CLOSED;
        }

        // 4. Check if registration hasn't started yet (Coming Soon)
        if ($regStartDate && $checkDate->lt($regStartDate)) {
            return TournamentStatusConstant::COMING_SOON;
        }

        // 5. Check if tournament start date is in the future (Coming Soon)
        if ($startDate && $checkDate->lt($startDate)) {
            return TournamentStatusConstant::COMING_SOON;
        }

        // 6. If tournament has dates set but we're before registration_end_date, it's Coming Soon
        if ($endDate || $regEndDate) {
            return TournamentStatusConstant::COMING_SOON;
        }

        // 7. Default: Registration is open
        return TournamentStatusConstant::REGISTRATION_OPEN;
    }

    // Create tournament
    public function store(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering store");
        try {
            // Backward compatibility: some clients send `status_id` instead of `tournament_status_id`
            if ($request->filled('status_id') && !$request->filled('tournament_status_id')) {
                $request->merge(['tournament_status_id' => $request->get('status_id')]);
            }

            $validated = $request->validate([
                'game_id' => 'required|uuid|exists:games,id',
                'alias' => 'required|string|max:50|unique:tournaments,alias',
                'name' => 'required|string|max:255',
                // Optional: allow creating tournaments without explicitly setting a status
                'tournament_status_id' => 'sometimes|nullable|uuid|exists:tournament_statuses,id',
                'categories' => 'required|array',
                'categories.*' => 'uuid|exists:tournament_bracket_types,id',
                'start_date' => 'required|date',
                'end_date' => 'required|date',
                'registration_start_date' => 'nullable|date',
                'registration_end_date' => 'required|date',
                'currency' => 'required|string|max:10',
                'tournament_link' => 'nullable|url',
                'stream_type' => 'nullable|string|in:twitch,youtube,facebook,custom',
                'stream_link' => 'nullable|url',
                'thumbnail' => 'nullable|string',
                'prize_pool_target' => 'nullable|numeric',
                'team_size' => 'nullable|integer|min:1',
                'max_teams' => 'nullable|integer|min:1',
                'country' => 'nullable|string|max:100',
                'images' => 'nullable|array',
                'images.*' => 'nullable|array',
                'images.*.is_primary' => 'sometimes|boolean',
                'images.*.file' => 'sometimes|file|image|max:5120', // max 5MB per image
                'rules' => 'nullable|array', // deprecated but still accepted if provided
                'registration_steps' => 'nullable|array',
                'registration_steps.*' => 'nullable|array',
                'registration_steps.*.step_text' => 'nullable|string',
                'registration_steps.*.description' => 'nullable|string',
                'registration_steps.*.order' => 'nullable|integer',
                'formats' => 'nullable|array',
                'formats.*' => 'nullable|array',
                'formats.*.format_text' => 'nullable|string',
                'formats.*.description' => 'nullable|string',
                'formats.*.order' => 'nullable|integer',
                'faqs' => 'nullable|array',
                'faqs.*' => 'nullable|array',
                'faqs.*.question' => 'nullable|string',
                'faqs.*.answer' => 'nullable|string',
                'organizer_name' => 'required|string',
                'organizer_email' => 'required|email',
                'organizer_avatar' => 'nullable|image|max:2048',
                'tagline' => 'nullable|string',
                'description' => 'nullable|string',
                'prize' => 'nullable|string|max:100',
                'tags' => 'required|array',
                'tags.*' => 'string',
                'is_free' => 'required|boolean',
                'entry_fee' => 'nullable|numeric|min:0',
                'tournament_reward_type_id' => 'required|uuid|exists:tournament_reward_types,id',
                'is_re_entry_allowed' => 'required|boolean',
                'is_entry_limited' => 'required|boolean',
                'prize_breakup' => 'nullable|array',
                'prize_breakup.*.place' => 'required|integer|min:1',
                'prize_breakup.*.percentage' => 'required|numeric|min:0|max:100',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|max:20',
            ]);

            if (!empty($validated['prize_breakup'])) {
                $totalPct = array_sum(array_column($validated['prize_breakup'], 'percentage'));
                if ($totalPct > 100) {
                    return ApiResponse::error('Total prize breakup percentage cannot exceed 100%', 422);
                }
            }

            // Custom date validation
            if (isset($validated['start_date']) && isset($validated['end_date'])) {
                if (strtotime($validated['start_date']) > strtotime($validated['end_date'])) {
                    return ApiResponse::error('Start date cannot be greater than end date', 422);
                }
            }

            if (isset($validated['registration_end_date']) && isset($validated['end_date'])) {
                if (strtotime($validated['registration_end_date']) > strtotime($validated['end_date'])) {
                    return ApiResponse::error('Registration end date cannot be greater than end date', 422);
                }
            }

            if (isset($validated['registration_end_date']) && isset($validated['start_date'])) {
                if (strtotime($validated['registration_end_date']) > strtotime($validated['start_date'])) {
                    return ApiResponse::error('Registration end date cannot be greater than start date', 422);
                }
            }

            if (isset($validated['registration_start_date']) && isset($validated['registration_end_date'])) {
                if (strtotime($validated['registration_start_date']) > strtotime($validated['registration_end_date'])) {
                    return ApiResponse::error('Registration start date cannot be greater than registration end date', 422);
                }
            }

            if (isset($validated['registration_start_date']) && isset($validated['start_date'])) {
                if (strtotime($validated['registration_start_date']) > strtotime($validated['start_date'])) {
                    return ApiResponse::error('Registration start date cannot be greater than start date', 422);
                }
            }

            // Conditional validation: team_size and max_teams required if is_entry_limited is true
            if (!empty($validated['is_entry_limited'])) {
                if (empty($validated['team_size'])) {
                    return ApiResponse::error('Team size is required when entry is limited', 422);
                }
                if (empty($validated['max_teams'])) {
                    return ApiResponse::error('Maximum teams is required when entry is limited', 422);
                }
            }

            // Conditional validation: entry_fee required if is_free is false
            if (isset($validated['is_free']) && !$validated['is_free'] && (empty($validated['entry_fee']) || $validated['entry_fee'] < 0)) {
                return ApiResponse::error('Entry fee is required and must be 0 or greater when tournament is not free', 422);
            }

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Validation successful for store request.");

            // When entry is not limited, default team_size/max_teams to 0 if not provided
            $payload = Arr::except($validated ?? [], ['categories', 'rules', 'registration_steps', 'formats', 'faqs', 'prize_breakup', 'translate_locales']);
            if (empty($validated['is_entry_limited'])) {
                if (!isset($payload['team_size']) || $payload['team_size'] === '' || $payload['team_size'] === null) {
                    $payload['team_size'] = 0;
                }
                if (!isset($payload['max_teams']) || $payload['max_teams'] === '' || $payload['max_teams'] === null) {
                    $payload['max_teams'] = 0;
                }
            }

            DB::beginTransaction();

            $tournament = Tournament::create($payload);

            // Handle Tags
            if (array_key_exists('tags', $validated)) {
                $this->tagService->syncTags($tournament, $validated['tags']);
            }

            // Handle organizer avatar upload & Optimize
            if ($request->hasFile('organizer_avatar')) {
                $file = $request->file('organizer_avatar');

                if (!str_starts_with($file->getMimeType(), 'image/')) {
                    throw new \Exception('Invalid image file for organizer avatar');
                }

                $optimized = $this->imageService->optimizeForUpload(
                    $file,
                    config('media.organizer_avatars.width', 200),
                    config('media.organizer_avatars.height', 200),
                    config('media.organizer_avatars.quality', 80)
                );

                $key = 'organizer_avatars/' . Str::uuid() . '.' . $optimized['extension'];

                $uploadSuccess = $this->storage->put($key, $optimized['content'], [
                    'ContentType' => $optimized['mime_type']
                ]);

                if (!$uploadSuccess) {
                    throw new \Exception("Failed to upload organizer avatar to S3");
                }

                $tournament->update(['organizer_avatar' => $key]);
            }

            // Handle categories (many-to-many). Expecting a categories relation on Tournament model.
            if ($request->has('categories')) {
                $incoming = collect($validated['categories'] ?? [])->filter()->toArray();
                try {
                    // Detach any existing (should be empty on create, but safe)
                    $tournament->categories()->detach();

                    // Attach new categories with UUIDs for 'id'
                    foreach ($incoming as $catId) {
                        $tournament->categories()->attach([
                            $catId => ['id' => (string) \Illuminate\Support\Str::uuid()]
                        ]);
                    }

                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : Categories attached successfully.");
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . ") : Failed to attach categories - " . $e->getMessage());
                }
            }

            // Handle images & Optimize
            if ($request->has('images')) {
                foreach ($request->images as $img) {
                    if (isset($img['file']) && $img['file'] instanceof \Illuminate\Http\UploadedFile) {
                        $file = $img['file'];

                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file for tournament');
                        }

                        $optimized = $this->imageService->optimizeForUpload(
                            $file,
                            config('media.tournaments.width', 1200),
                            config('media.tournaments.height', 630),
                            config('media.tournaments.quality', 80)
                        );

                        $path = 'tournaments/' . Str::uuid() . '.' . $optimized['extension'];

                        $uploadSuccess = $this->storage->put($path, $optimized['content'], [
                            'ContentType' => $optimized['mime_type']
                        ]);

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload tournament image to S3");
                        }

                        TournamentImage::create([
                            'tournament_id' => $tournament->id,
                            'image_path' => $path,
                            'is_primary' => !empty($img['is_primary']),
                        ]);
                    }
                }
            }

            // Handle deprecated rules if provided
            if (!empty($validated['rules'])) {
                foreach ($validated['rules'] as $rule) {
                    TournamentRule::create([
                        'tournament_id' => $tournament->id,
                        'rule_text' => $rule,
                    ]);
                }
            }

            // Handle registration_steps
            if (array_key_exists('registration_steps', $validated)) {
                $steps = $validated['registration_steps'] ?? [];
                foreach (array_values($steps) as $index => $step) {
                    $stepText = is_array($step) ? ($step['step_text'] ?? $step['description'] ?? '') : (string) $step;
                    $order = $index + 1;
                    TournamentRegistrationStep::create([
                        'tournament_id' => $tournament->id,
                        'step_text' => $stepText,
                        'order' => (int) ($step['order'] ?? $order),
                    ]);
                }
            }

            // Handle formats
            if (array_key_exists('formats', $validated)) {
                $formats = $validated['formats'] ?? [];
                foreach (array_values($formats) as $index => $format) {
                    $formatText = is_array($format) ? ($format['format_text'] ?? $format['description'] ?? '') : (string) $format;
                    $order = $index + 1;
                    TournamentFormat::create([
                        'tournament_id' => $tournament->id,
                        'format_text' => $formatText,
                        'order' => (int) ($format['order'] ?? $order),
                    ]);
                }
            }

            // Handle prize breakup
            if (!empty($validated['prize_breakup'])) {
                $totalPrize = isset($payload['prize']) ? (float) $payload['prize'] : 0;
                foreach ($validated['prize_breakup'] as $row) {
                    $pct = (float) ($row['percentage'] ?? 0);
                    $amount = $totalPrize > 0 ? round($totalPrize * $pct / 100, 2) : 0;
                    TournamentPrizeBreakup::create([
                        'tournament_id' => $tournament->id,
                        'place' => (int) ($row['place'] ?? 1),
                        'percentage' => $pct,
                        'amount' => $amount,
                    ]);
                }
            }

            if (array_key_exists('faqs', $validated)) {
                $faqs = $validated['faqs'] ?? [];
                foreach ($faqs as $faq) {
                    $tournament->faqs()->create([
                        'question' => $faq['question'] ?? null,
                        'answer' => $faq['answer'] ?? null,
                    ]);
                }
            }

            $tournament->load('images.translations', 'rules.translations', 'game.translations', 'categories.translations', 'registrationSteps.translations', 'formats.translations', 'faqs.translations', 'tags', 'prizeBreakups');

            $translateLocales = $validated['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncTournamentTranslations($tournament, $translateLocales, null);
            }

            // If organizer avatar exists, generate temporary URL
            if (!empty($tournament->organizer_avatar)) {
                $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl($tournament->organizer_avatar, config('app.aws_temp_url_expires'));
            }
            // Add presigned URLs for images
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            $tournament->setAttribute('prize_breakups', $tournament->prizeBreakups ?? []);

            $locale = $this->getRequestLocale($request);
            $data = TranslationHelper::applyToModels($tournament, $locale);
            $data->setAttribute('translated_languages', $tournament->getAvailableTranslationLocales());
            if (isset($data->registrationSteps)) {
                $data->registration_steps = $data->registrationSteps;
                unset($data->registrationSteps);
            }
            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament created successfully.");
            return ApiResponse::success(
                $data,
                'Tournament created successfully',
                201
            );
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }


    // Update tournament
    public function update(Request $request, Tournament $tournament)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering update for id {$tournament->id}");
        try {
            $tournament = Tournament::findOrFail($tournament->id);
            $originalBaseFields = [
                'name' => $tournament->name ?? '',
                'tagline' => $tournament->tagline ?? '',
                'description' => $tournament->description ?? '',
            ];

            /**
             * Capture ORIGINAL (pre-update) English/source values for nested relations.
             * Why: Models use Translatable + a saved() hook that updates literals['en'] immediately
             * when step_text/format_text/question/answer changes. If we compute "originalFields"
             * from translations after the update, we may read the NEW value and sourceChanged=false,
             * so existing locales won't be re-translated even though English changed.
             */
            $originalRegistrationStepTextById = $tournament->registrationSteps()
                ->get()
                ->mapWithKeys(fn($s) => [$s->id => ($s->getOriginal('step_text') ?? '')])
                ->all();
            $originalFormatTextById = $tournament->formats()
                ->get()
                ->mapWithKeys(fn($f) => [$f->id => ($f->getOriginal('format_text') ?? '')])
                ->all();
            $originalFaqFieldsById = $tournament->faqs()
                ->get()
                ->mapWithKeys(fn($faq) => [
                    $faq->id => [
                        'question' => $faq->getOriginal('question') ?? null,
                        'answer' => $faq->getOriginal('answer') ?? null,
                    ]
                ])
                ->all();

            $validated = $request->validate([
                'game_id' => 'sometimes|uuid|exists:games,id',
                'alias' => 'sometimes|string|max:50|unique:tournaments,alias,' . $tournament->id,
                'name' => 'sometimes|string|max:255',
                'tournament_status_id' => 'sometimes|uuid|exists:tournament_statuses,id',
                'categories' => 'nullable|array',
                'categories.*' => 'uuid|exists:tournament_bracket_types,id',
                'start_date' => 'sometimes|date',
                'end_date' => 'sometimes|date',
                'registration_start_date' => 'nullable|date',
                'registration_end_date' => 'sometimes|date',
                'currency' => 'sometimes|string|max:10',
                'tournament_link' => 'nullable|url',
                'stream_type' => 'nullable|string|in:twitch,youtube,facebook,custom',
                'stream_link' => 'nullable|url',
                'thumbnail' => 'nullable|string',
                'prize_pool_target' => 'nullable|numeric',
                'team_size' => 'nullable|integer|min:1',
                'max_teams' => 'nullable|integer|min:1',
                'country' => 'nullable|string|max:100',
                'images' => 'nullable|array',
                'images.*' => 'nullable|array',
                'images.*.id' => 'sometimes|uuid|exists:tournament_images,id',
                'images.*.is_primary' => 'sometimes|boolean',
                'images.*.file' => 'sometimes|file|image|max:5120', // max 5MB per image
                'rules' => 'nullable|array', // deprecated
                'registration_steps' => 'nullable|array',
                'registration_steps.*' => 'nullable|array',
                'registration_steps.*.step_text' => 'nullable|string',
                'registration_steps.*.description' => 'nullable|string',
                'registration_steps.*.order' => 'nullable|integer',
                'formats' => 'nullable|array',
                'formats.*' => 'nullable|array',
                'formats.*.format_text' => 'nullable|string',
                'formats.*.description' => 'nullable|string',
                'formats.*.order' => 'nullable|integer',
                'faqs' => 'nullable|array',
                'faqs.*' => 'nullable|array',
                'faqs.*.question' => 'nullable|string',
                'faqs.*.answer' => 'nullable|string',
                'organizer_avatar' => 'nullable|image',
                'tagline' => 'nullable|string',
                'description' => 'nullable|string',
                'prize' => 'nullable|string|max:100',
                'tags' => 'required|array',
                'tags.*' => 'string',
                'is_free' => 'sometimes|boolean',
                'entry_fee' => 'nullable|numeric|min:0',
                'tournament_reward_type_id' => 'sometimes|uuid|exists:tournament_reward_types,id',
                'is_re_entry_allowed' => 'sometimes|boolean',
                'is_entry_limited' => 'sometimes|boolean',
                'prize_breakup' => 'nullable|array',
                'prize_breakup.*.place' => 'required|integer|min:1',
                'prize_breakup.*.percentage' => 'required|numeric|min:0|max:100',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|max:20',
            ]);

            if (!empty($validated['prize_breakup'])) {
                $totalPct = array_sum(array_column($validated['prize_breakup'], 'percentage'));
                if ($totalPct > 100) {
                    return ApiResponse::error('Total prize breakup percentage cannot exceed 100%', 422);
                }
            }

            // Custom date validation
            $startDate = $validated['start_date'] ?? $tournament->start_date;
            $endDate = $validated['end_date'] ?? $tournament->end_date;
            $registrationStartDate = $validated['registration_start_date'] ?? $tournament->registration_start_date;
            $registrationEndDate = $validated['registration_end_date'] ?? $tournament->registration_end_date;

            if ($startDate && $endDate) {
                if (strtotime($startDate) > strtotime($endDate)) {
                    return ApiResponse::error('Start date cannot be greater than end date', 422);
                }
            }

            if ($registrationEndDate && $endDate) {
                if (strtotime($registrationEndDate) > strtotime($endDate)) {
                    return ApiResponse::error('Registration end date cannot be greater than end date', 422);
                }
            }

            if ($registrationEndDate && $startDate) {
                if (strtotime($registrationEndDate) > strtotime($startDate)) {
                    return ApiResponse::error('Registration end date cannot be greater than start date', 422);
                }
            }

            if ($registrationStartDate && $registrationEndDate) {
                if (strtotime($registrationStartDate) > strtotime($registrationEndDate)) {
                    return ApiResponse::error('Registration start date cannot be greater than registration end date', 422);
                }
            }

            if ($registrationStartDate && $startDate) {
                if (strtotime($registrationStartDate) > strtotime($startDate)) {
                    return ApiResponse::error('Registration start date cannot be greater than start date', 422);
                }
            }

            // Conditional validation: team_size and max_teams required if is_entry_limited is true
            $isEntryLimited = $validated['is_entry_limited'] ?? $tournament->is_entry_limited;
            if ($isEntryLimited) {
                $teamSize = $validated['team_size'] ?? $tournament->team_size;
                if (empty($teamSize)) {
                    return ApiResponse::error('Team size is required when entry is limited', 422);
                }
                $maxTeams = $validated['max_teams'] ?? $tournament->max_teams;
                if (empty($maxTeams)) {
                    return ApiResponse::error('Maximum teams is required when entry is limited', 422);
                }
            }

            // Conditional validation: entry_fee required if is_free is false
            $isFree = isset($validated['is_free']) ? $validated['is_free'] : $tournament->is_free;
            if (!$isFree) {
                $entryFee = $validated['entry_fee'] ?? $tournament->entry_fee;
                if (empty($entryFee) || $entryFee < 0) {
                    return ApiResponse::error('Entry fee is required and must be 0 or greater when tournament is not free', 422);
                }
            }

            Log::debug(__METHOD__ . "(" . __LINE__ . ") : Validation successful for update request.");

            $payload = Arr::except($validated ?? [], ['categories', 'rules', 'registration_steps', 'formats', 'faqs', 'prize_breakup', 'translate_locales']);
            if (!$isEntryLimited) {
                if (!isset($payload['team_size']) || $payload['team_size'] === '' || $payload['team_size'] === null) {
                    $payload['team_size'] = 0;
                }
                if (!isset($payload['max_teams']) || $payload['max_teams'] === '' || $payload['max_teams'] === null) {
                    $payload['max_teams'] = 0;
                }
            }

            $tournament->update($payload);

            /** Handle prize breakup */
            if (array_key_exists('prize_breakup', $validated)) {
                $tournament->prizeBreakups()->delete();
                if (!empty($validated['prize_breakup'])) {
                    $totalPrize = isset($validated['prize']) ? (float) $validated['prize'] : (float) $tournament->prize;
                    foreach ($validated['prize_breakup'] as $row) {
                        $pct = (float) ($row['percentage'] ?? 0);
                        $amount = $totalPrize > 0 ? round($totalPrize * $pct / 100, 2) : 0;
                        TournamentPrizeBreakup::create([
                            'tournament_id' => $tournament->id,
                            'place' => (int) ($row['place'] ?? 1),
                            'percentage' => $pct,
                            'amount' => $amount,
                        ]);
                    }
                }
            }

            // Handle Tags
            if (array_key_exists('tags', $validated)) {
                $this->tagService->syncTags($tournament, $validated['tags']);
            }

            // Handle organizer avatar upload & Optimize
            if ($request->hasFile('organizer_avatar')) {
                $file = $request->file('organizer_avatar');

                if (!str_starts_with($file->getMimeType(), 'image/')) {
                    throw new \Exception('Invalid image file for organizer avatar');
                }

                $optimized = $this->imageService->optimizeForUpload(
                    $file,
                    config('media.organizer_avatars.width', 200),
                    config('media.organizer_avatars.height', 200),
                    config('media.organizer_avatars.quality', 80)
                );

                $key = 'organizer_avatars/' . Str::uuid() . '.' . $optimized['extension'];

                $uploadSuccess = $this->storage->put($key, $optimized['content'], [
                    'ContentType' => $optimized['mime_type']
                ]);

                if (!$uploadSuccess) {
                    throw new \Exception("Failed to upload organizer avatar to S3");
                }

                // Delete old avatar if exists
                if (!empty($tournament->organizer_avatar)) {
                    try {
                        $this->storage->delete($tournament->organizer_avatar);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to delete old organizer avatar.", [
                            'organizer_avatar' => $tournament->organizer_avatar,
                            'error' => $e->getMessage()
                        ]);
                    }
                }

                $tournament->update(['organizer_avatar' => $key]);
            }

            /** Handle Categories */
            if ($request->has('categories')) {
                $incoming = collect($validated['categories'] ?? [])->filter()->toArray();
                try {
                    // Detach any existing (should be empty on create, but safe)
                    $tournament->categories()->detach();

                    // Attach new categories with UUIDs for 'id'
                    foreach ($incoming as $catId) {
                        $tournament->categories()->attach([
                            $catId => ['id' => (string) \Illuminate\Support\Str::uuid()]
                        ]);
                    }

                    Log::debug(__METHOD__ . "(" . __LINE__ . ") : Categories attached successfully.");
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . ") : Failed to attach categories - " . $e->getMessage());
                }
            }

            /** Handle Images & Optimize */
            if ($request->has('images')) {
                // IDs of incoming images
                $incomingIds = collect($request->images)
                    ->filter(fn($img) => is_array($img))
                    ->pluck('id')
                    ->filter()
                    ->toArray();

                // Delete removed images
                $toDelete = $tournament->images()->whereNotIn('id', $incomingIds)->get();
                foreach ($toDelete as $img) {
                    $this->storage->delete($img->image_path);
                    $img->delete();
                }

                // Add/update images
                foreach ($request->images as $img) {
                    if (!is_array($img)) {
                        continue;
                    }

                    if (!empty($img['id'])) {
                        // Update primary flag
                        $tournament->images()
                            ->where('id', $img['id'])
                            ->update(['is_primary' => !empty($img['is_primary'])]);
                    } elseif (!empty($img['file']) && $img['file'] instanceof \Illuminate\Http\UploadedFile) {
                        // Add and optimize new image
                        $file = $img['file'];

                        if (!str_starts_with($file->getMimeType(), 'image/')) {
                            throw new \Exception('Invalid image file for tournament');
                        }

                        $optimized = $this->imageService->optimizeForUpload(
                            $file,
                            config('media.tournaments.width', 1200),
                            config('media.tournaments.height', 630),
                            config('media.tournaments.quality', 80)
                        );

                        $path = 'tournaments/' . Str::uuid() . '.' . $optimized['extension'];

                        $uploadSuccess = $this->storage->put($path, $optimized['content'], [
                            'ContentType' => $optimized['mime_type']
                        ]);

                        if (!$uploadSuccess) {
                            throw new \Exception("Failed to upload tournament image to S3");
                        }

                        $tournament->images()->create([
                            'id' => (string) \Illuminate\Support\Str::uuid(),
                            'image_path' => $path,
                            'is_primary' => !empty($img['is_primary']),
                        ]);
                    }
                }
            }

            // /** Handle Rules (deprecated) */
            // if ($request->has('rules')) {
            //     TournamentRule::where('tournament_id', $tournament->id)->delete();
            //     foreach ($request->rules as $rule) {
            //         TournamentRule::create([
            //             'tournament_id' => $tournament->id,
            //             'rule_text' => $rule,
            //         ]);
            //     }
            // } else {
            //     TournamentRule::where('tournament_id', $tournament->id)->delete();
            // }


            /** Handle registration_steps - update in place to preserve existing translations */
            if (array_key_exists('registration_steps', $validated)) {
                $steps = array_values($validated['registration_steps'] ?? []);
                $existing = $tournament->registrationSteps()->orderBy('order')->get();
                foreach ($steps as $index => $step) {
                    $stepText = strval($step['step_text'] ?? '');
                    $stepOrder = (int) ($step['order'] ?? $index + 1);
                    if (isset($existing[$index])) {
                        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Updating registration step: " . $stepText . " with order: " . $stepOrder);
                        $existing[$index]->update(['step_text' => $stepText, 'order' => $stepOrder]);
                    } else {
                        $tournament->registrationSteps()->create(['step_text' => $stepText, 'order' => $stepOrder]);
                    }
                }
                foreach (array_slice($existing->all(), count($steps)) as $extra) {
                    $extra->delete();
                }
            } else {
                $tournament->registrationSteps()->delete();
            }

            /** Handle formats - update in place to preserve existing translations */
            if (array_key_exists('formats', $validated)) {
                $formats = array_values($validated['formats'] ?? []);
                $existing = $tournament->formats()->orderBy('order')->get();
                foreach ($formats as $index => $format) {
                    $formatText = is_array($format) ? ($format['format_text'] ?? $format['description'] ?? '') : (string) $format;
                    $order = $index + 1;
                    $formatOrder = (int) ($format['order'] ?? $order);
                    if (isset($existing[$index])) {
                        $existing[$index]->update(['format_text' => $formatText, 'order' => $formatOrder]);
                    } else {
                        $tournament->formats()->create(['format_text' => $formatText, 'order' => $formatOrder]);
                    }
                }
                foreach (array_slice($existing->all(), count($formats)) as $extra) {
                    $extra->delete();
                }
            } else {
                $tournament->formats()->delete();
            }

            /** Handle faqs - update in place to preserve existing translations */
            if (array_key_exists('faqs', $validated)) {
                $faqs = array_values($validated['faqs'] ?? []);
                $existing = $tournament->faqs()->orderBy('id')->get();
                foreach ($faqs as $index => $faq) {
                    $question = $faq['question'] ?? null;
                    $answer = $faq['answer'] ?? null;
                    if (isset($existing[$index])) {
                        $existing[$index]->update(['question' => $question, 'answer' => $answer]);
                    } else {
                        $tournament->faqs()->create(['question' => $question, 'answer' => $answer]);
                    }
                }
                foreach (array_slice($existing->all(), count($faqs)) as $extra) {
                    $extra->delete();
                }
            } else {
                $tournament->faqs()->delete();
            }

            /** Reload relations & add presigned URLs */
            $tournament->load('images.translations', 'rules.translations', 'game.translations', 'categories.translations', 'registrationSteps.translations', 'formats.translations', 'faqs.translations', 'tags', 'prizeBreakups');

            // English = user input (no AI). Others: translate when new or when English changed.
            // Include existing translated_languages + newly selected translate_locales
            $translateLocales = $validated['translate_locales'] ?? [];
            $existingLocales = $tournament->getAvailableTranslationLocales();
            $allLocales = array_values(array_unique(array_merge($existingLocales, $translateLocales)));
            $localesToSync = !empty($allLocales) ? $allLocales : ['en'];

            // If organizer avatar exists, generate temporary URL
            if (!empty($tournament->organizer_avatar)) {
                $tournament->organizer_avatar_url = $this->storage->presignedDownloadUrl($tournament->organizer_avatar, config('app.aws_temp_url_expires'));
            }
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            $tournament->setAttribute('prize_breakups', $tournament->prizeBreakups ?? []);

            // Sync translations BEFORE applyToModels so literals have fresh DB values.
            // applyToModels reads literals; if we run it first, it overwrites step_text with stale literals,
            // and syncTournamentTranslations would then persist that old data.
            TranslationHelper::updateLiteralsFromConfig($tournament, $request);
            $this->syncTournamentTranslations(
                $tournament,
                $localesToSync,
                $originalBaseFields,
                [
                    'registration_steps' => $originalRegistrationStepTextById,
                    'formats' => $originalFormatTextById,
                    'faqs' => $originalFaqFieldsById,
                ]
            );

            $locale = $this->getRequestLocale($request);
            $data = TranslationHelper::applyToModels($tournament, $locale);

            if (isset($data->registrationSteps)) {
                $data->registration_steps = $data->registrationSteps;
                unset($data->registrationSteps);
            }
            $data->setAttribute('translated_languages', $tournament->getAvailableTranslationLocales());

            DB::commit();
            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament updated successfully.");
            return ApiResponse::success(
                $data,
                'Tournament updated successfully'
            );
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }



    // Delete tournament
    public function destroy($id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering destroy for id {$id}");
        DB::beginTransaction();
        try {
            $tournament = Tournament::with(['images', 'rules', 'categories', 'registrationSteps', 'formats', 'translations'])->findOrFail($id);

            // Delete images from S3 first
            foreach ($tournament->images as $image) {
                try {
                    $this->storage->delete($image->image_path);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . ") : Failed to delete image {$image->id} from S3: " . $e->getMessage());
                }
            }

            // Detach categories (pivot table)
            try {
                $tournament->categories()->detach();
            } catch (\Throwable $e) {
                Log::warning(__METHOD__ . "(" . __LINE__ . ") : Failed to detach categories - " . $e->getMessage());
            }

            // Finally soft delete the tournament itself (rules + images handled in booted)
            $tournament->delete();

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament {$id} soft deleted successfully.");
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('tournament_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Tournament not found for deletion: {$id}");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }



    /**
     * Set primary image
     */
    public function setPrimaryImage(Tournament $tournament, $imageId)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering setPrimaryImage for tournament {$tournament->id}");
        try {
            $tournament->images()->update(['is_primary' => false]);

            $image = $tournament->images()->where('id', $imageId)->firstOrFail();
            $image->update(['is_primary' => true]);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Primary image updated for tournament {$tournament->id}");
            return ApiResponse::success([], $this->translationService->getTranslationForApiResponse('primary_image_updated', 'messages'));
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Failed to update primary image - " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_update_primary_image', 'messages'), 500);
        }
    }

    /**
     * Toggle tournament status (accepts optional tournament_status_id in request)
     */
    public function toggleStatus(Request $request, Tournament $tournament)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering toggleStatus for tournament {$tournament->id}");
        try {
            // ✅ If a status ID is explicitly provided
            if ($request->filled('tournament_status_id')) {
                $newStatus = $request->get('tournament_status_id');
                $tournament->tournament_status_id = $newStatus;
                $tournament->save();

                Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament status updated to {$newStatus}");
                return ApiResponse::success(['status' => $tournament->tournament_status_id], $this->translationService->getTranslationForApiResponse('tournament_status_updated', 'messages'));
            }

            // Fallback: toggle between LIVE and FINISHED
            $live = TournamentStatus::where('code', 'LIVE')
                ->orWhere('name', 'LIVE')
                ->first();

            $finished = TournamentStatus::where('code', 'FINISHED')
                ->orWhere('name', 'FINISHED')
                ->first();

            if ($live && $finished) {
                $tournament->tournament_status_id = ($tournament->tournament_status_id === $live->id)
                    ? $finished->id
                    : $live->id;

                $tournament->save();

                Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament status toggled");
                return ApiResponse::success(['status' => $tournament->tournament_status_id], $this->translationService->getTranslationForApiResponse('tournament_status_updated', 'messages'));
            }

            Log::warning(__METHOD__ . "(" . __LINE__ . ") : Cannot toggle status - no fallback statuses found and no tournament_status_id provided");
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('no_status_specified', 'messages'), 400);
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Failed to toggle status - " . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_toggle_status', 'messages'), 500);
        }
    }

    /**
     * List all tournament statuses
     */
    public function statuses()
    {
        try {
            $statuses = TournamentStatus::with('translations')->select(['id', 'name', 'display_name', 'description'])->get();
            $data = TranslationHelper::applyTranslations($statuses);
            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(): Failed to fetch tournament statuses - " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tournament statuses',
            ], 500);
        }
    }

    /**
     * List all tournament categories (bracket types)
     */
    public function categories()
    {
        try {
            $categories = TournamentBracketType::with('translations')->select(['id', 'name', 'display_name', 'description'])->get();
            $data = TranslationHelper::applyTranslations($categories);
            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(): Failed to fetch tournament categories - " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tournament categories',
            ], 500);
        }
    }

    /**
     * List all tournament reward types
     */
    public function rewardTypes()
    {
        try {
            $rewardTypes = TournamentRewardType::select(['id', 'name', 'display_name', 'description'])->get();
            return response()->json([
                'success' => true,
                'data' => $rewardTypes,
            ]);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(): Failed to fetch tournament reward types - " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tournament reward types',
            ], 500);
        }
    }

    public function updateTournamentStatus(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTournamentStatus");

        try {
            DB::beginTransaction();

            $status = TournamentStatus::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:tournament_statuses,name,' . $status->id,
                'display_name' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
            ]);

            // Update base fields
            $status->update($data);

            // Update translations using only fields from config
            TranslationHelper::updateLiteralsFromConfig($status, $request);
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament status updated successfully", [
                'status_id' => $status->id,
                'data' => $data,
            ]);

            return ApiResponse::success($status, $this->translationService->getTranslationForApiResponse('tournament_status_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_status_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateTranslationsForTournamentStatus(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslationsForTournamentStatus");

        try {
            DB::beginTransaction();

            $status = TournamentStatus::findOrFail($id);
            $locale = App::getLocale();

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
                'display_name' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
            ]);

            $baseFields = array_intersect_key($data, array_flip(['name', 'display_name', 'description']));
            if (!empty($baseFields)) {
                $translation = $status->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $status->load('translations');
            $status = TranslationHelper::applyToModels($status);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament status translations updated", [
                'status_id' => $status->id,
                'locale' => $locale,
                'fields' => $data,
            ]);

            return ApiResponse::success($status, $this->translationService->getTranslationForApiResponse('tournament_status_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_status_not_found', 'messages'), 404);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateTournamentCategories(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTournamentCategories");

        try {
            DB::beginTransaction();

            $category = TournamentBracketType::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:tournament_bracket_types,name,' . $category->id,
                'description' => 'nullable|string',
                'display_name' => 'sometimes|string|max:255',
            ]);

            // Update base fields
            $category->update($data);

            // Update translations using only fields from config
            TranslationHelper::updateLiteralsFromConfig($category, $request);

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament category updated successfully", [
                'category_id' => $category->id,
                'data' => $data,
            ]);

            return ApiResponse::success($category, $this->translationService->getTranslationForApiResponse('tournament_category_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_category_not_found', 'messages'), 404);
        } catch (ValidationException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateTranslationsForTournamentCategories(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslationsForTournamentCategories");

        try {
            DB::beginTransaction();

            $category = TournamentBracketType::findOrFail($id);
            $locale = App::getLocale();

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
                'display_name' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
            ]);

            $baseFields = array_intersect_key($data, array_flip(['name', 'display_name', 'description']));
            if (!empty($baseFields)) {
                $translation = $category->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $category->load('translations');
            $category = TranslationHelper::applyToModels($category);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament category translations updated", [
                'category_id' => $category->id,
                'locale' => $locale,
                'fields' => $data,
            ]);

            return ApiResponse::success($category, $this->translationService->getTranslationForApiResponse('tournament_category_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_category_not_found', 'messages'), 404);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Remove all translations for a single locale for the given tournament and related models
     * (Tournament, TournamentImage, TournamentRegistrationStep, TournamentFormat, TournamentFaq, TournamentRule).
     * Does not delete translation rows; removes only the given locale from literals.
     */
    public function deleteTranslationsForLocale(Tournament $tournament, string $locale)
    {
        try {
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error('Invalid locale.', 422);
            }

            $updated = 0;

            if ($this->moduleTranslationService->removeLocaleForReference(Tournament::class, $tournament->getKey(), $locale)) {
                $updated++;
            }

            $tournament->loadMissing(['images', 'registrationSteps', 'formats', 'faqs', 'rules']);

            foreach ($tournament->images as $image) {
                if ($this->moduleTranslationService->removeLocaleForReference(TournamentImage::class, $image->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($tournament->registrationSteps as $step) {
                if ($this->moduleTranslationService->removeLocaleForReference(TournamentRegistrationStep::class, $step->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($tournament->formats as $format) {
                if ($this->moduleTranslationService->removeLocaleForReference(TournamentFormat::class, $format->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($tournament->faqs as $faq) {
                if ($this->moduleTranslationService->removeLocaleForReference(TournamentFaq::class, $faq->getKey(), $locale)) {
                    $updated++;
                }
            }
            foreach ($tournament->rules as $rule) {
                if ($this->moduleTranslationService->removeLocaleForReference(TournamentRule::class, $rule->getKey(), $locale)) {
                    $updated++;
                }
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                $this->translationService->getTranslationForApiResponse('tournament_translations_locale_removed', 'messages')
                    ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error('Delete tournament translations for locale error: ' . $e->getMessage(), [
                'tournament_id' => $tournament->getKey(),
                'locale' => $locale ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations");

        try {
            DB::beginTransaction();

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
                'tagline' => 'nullable|string',
                'description' => 'nullable|string',
                'images' => 'nullable|array',
                'images.*.id' => 'required|uuid|exists:tournament_images,id',
                'images.*.file' => 'required|image',
                'rules' => 'nullable|array',
                'rules.*.id' => 'required|uuid|exists:tournament_rules,id',
                'rules.*.rule_text' => 'required|string',
                'registration_steps' => 'nullable|array',
                'registration_steps.*.id' => 'required|uuid|exists:tournament_registration_steps,id',
                'registration_steps.*.step_text' => 'required|string',
                'formats' => 'nullable|array',
                'formats.*.id' => 'required|uuid|exists:tournament_formats,id',
                'formats.*.format_text' => 'required|string',
                'faqs' => 'nullable|array',
                'faqs.*.id' => 'required|uuid|exists:tournament_faqs,id',
                'faqs.*.question' => 'nullable|string',
                'faqs.*.answer' => 'nullable|string',
            ]);

            $tournament = Tournament::findOrFail($id);

            // ----------------------
            // Tournament base fields
            // ----------------------
            $baseFields = array_intersect_key($data, array_flip(['name', 'tagline', 'description']));
            if (!empty($baseFields)) {
                $translation = $tournament->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);

                Log::debug('[TournamentTranslation][UPDATE] Base fields updated', [
                    'tournament_id' => $tournament->id,
                    'locale' => $locale,
                    'fields' => $baseFields
                ]);
            }

            // ----------------------
            // Images translations
            // ----------------------
            if (!empty($data['images'])) {
                foreach ($data['images'] as $imgData) {
                    if (!empty($imgData['id'])) {
                        // Existing image
                        $image = TournamentImage::findOrFail($imgData['id']);
                        $imageTranslation = $image->translations()->firstOrCreate([], ['literals' => []]);
                        $literals = $imageTranslation->literals ?? [];

                        // Use uploaded file if provided, otherwise fallback to "en"
                        if (!empty($imgData['file']) && $imgData['file'] instanceof \Illuminate\Http\UploadedFile) {
                            $path = $this->storage->putFile('tournaments', $imgData['file']);
                            $literals[$locale] = ['image_path' => $path];
                        } else {
                            $literals[$locale] = ['image_path' => $image->getTranslatedValue('image_path', 'en')];
                        }

                        $imageTranslation->update(['literals' => $literals]);
                    }
                }
            }


            // ----------------------
            // Rules translations
            // ----------------------
            if (!empty($data['rules'])) {
                foreach ($data['rules'] as $ruleData) {
                    $rule = TournamentRule::findOrFail($ruleData['id']);
                    $ruleTranslation = $rule->translations()->firstOrCreate([], ['literals' => []]);
                    $ruleLiterals = $ruleTranslation->literals ?? [];
                    $ruleLiterals[$locale] = array_merge($ruleLiterals[$locale] ?? [], [
                        'rule_text' => $ruleData['rule_text']
                    ]);
                    $ruleTranslation->update(['literals' => $ruleLiterals]);

                    Log::debug('[TournamentTranslation][UPDATE] Rule translation updated', [
                        'rule_id' => $rule->id,
                        'locale' => $locale,
                        'rule_text' => $ruleData['rule_text']
                    ]);
                }
            }

            // ----------------------
            // Registration steps translations
            // ----------------------
            if (!empty($data['registration_steps'])) {
                foreach ($data['registration_steps'] as $stepData) {
                    $step = TournamentRegistrationStep::findOrFail($stepData['id']);
                    $stepTranslation = $step->translations()->firstOrCreate([], ['literals' => []]);
                    $stepLiterals = $stepTranslation->literals ?? [];
                    $stepLiterals[$locale] = array_merge($stepLiterals[$locale] ?? [], [
                        'step_text' => $stepData['step_text']
                    ]);
                    $stepTranslation->update(['literals' => $stepLiterals]);

                    Log::debug('[TournamentTranslation][UPDATE] Registration step translation updated', [
                        'step_id' => $step->id,
                        'locale' => $locale,
                        'step_text' => $stepData['step_text']
                    ]);
                }
            }

            // ----------------------
            // Formats translations
            // ----------------------
            if (!empty($data['formats'])) {
                foreach ($data['formats'] as $formatData) {
                    $format = TournamentFormat::findOrFail($formatData['id']);
                    $formatTranslation = $format->translations()->firstOrCreate([], ['literals' => []]);
                    $formatLiterals = $formatTranslation->literals ?? [];
                    $formatLiterals[$locale] = array_merge($formatLiterals[$locale] ?? [], [
                        'format_text' => $formatData['format_text']
                    ]);
                    $formatTranslation->update(['literals' => $formatLiterals]);

                    Log::debug('[TournamentTranslation][UPDATE] Format translation updated', [
                        'format_id' => $format->id,
                        'locale' => $locale,
                        'format_text' => $formatData['format_text']
                    ]);
                }
            }

            // ----------------------
            // FAQs translations
            // ----------------------
            if (!empty($data['faqs'])) {
                foreach ($data['faqs'] as $faqData) {
                    $faq = TournamentFaq::findOrFail($faqData['id']);
                    $faqTranslation = $faq->translations()->firstOrCreate([], ['literals' => []]);
                    $faqLiterals = $faqTranslation->literals ?? [];
                    $faqLiterals[$locale] = array_merge($faqLiterals[$locale] ?? [], [
                        'question' => $faqData['question'] ?? null,
                        'answer' => $faqData['answer'] ?? null
                    ]);
                    $faqTranslation->update(['literals' => $faqLiterals]);

                    Log::debug('[TournamentTranslation][UPDATE] FAQ translation updated', [
                        'faq_id' => $faq->id,
                        'locale' => $locale,
                        'question' => $faqData['question'] ?? null,
                        'answer' => $faqData['answer'] ?? null
                    ]);
                }
            }

            // Reload relations
            $tournament->load('translations', 'images.translations', 'rules.translations', 'registrationSteps.translations', 'formats.translations', 'faqs.translations');

            DB::commit();

            $tournament = TranslationHelper::applyToModels($tournament);


            // Add presigned URLs for images
            foreach ($tournament->images as $image) {
                try {
                    $image->image_url = $this->storage->presignedDownloadUrl(
                        $image->image_path,
                        config('app.aws_temp_url_expires')
                    );
                } catch (\Throwable $e) {
                    $image->image_url = null;
                }
            }

            if (isset($tournament->registrationSteps)) {
                $tournament->registration_steps = $tournament->registrationSteps;
                unset($tournament->registrationSteps);
            }

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Tournament translations updated successfully.");
            return ApiResponse::success($tournament, $this->translationService->getTranslationForApiResponse('tournament_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage(), [
                'tournament_id' => $id,
                'request' => $request->all()
            ]);
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function toggleFeatured($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling featured status for tournament ID: {$id}");

        try {
            DB::beginTransaction();

            $tournament = Tournament::findOrFail($id);

            $tournament->is_featured = !$tournament->is_featured;
            $tournament->save();

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Tournament featured status updated successfully", [
                'tournament_id' => $tournament->id,
                'is_featured' => $tournament->is_featured
            ]);

            return ApiResponse::success($tournament, $this->translationService->getTranslationForApiResponse('tournament_featured_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Tournament not found", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Error updating featured status", [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_update_featured_status', 'messages'), 500);
        }
    }

    /**
     * Toggle is_for_teams status for a tournament
     */
    public function toggleForTeams($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling is_for_teams status for tournament ID: {$id}");

        try {
            DB::beginTransaction();

            $tournament = Tournament::findOrFail($id);

            $tournament->is_for_teams = !$tournament->is_for_teams;
            $tournament->save();

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Tournament is_for_teams status updated successfully", [
                'tournament_id' => $tournament->id,
                'is_for_teams' => $tournament->is_for_teams
            ]);

            // Use different messages based on the new status
            $messageKey = $tournament->is_for_teams
                ? 'tournament_now_available_for_teams'
                : 'tournament_no_longer_available_for_teams';

            return ApiResponse::success(
                ['is_for_teams' => $tournament->is_for_teams],
                $this->translationService->getTranslationForApiResponse($messageKey, 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Tournament not found", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Error updating is_for_teams status", [
                'error' => $e->getMessage(),
                'id' => $id
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('failed_to_update_for_teams_status', 'messages'),
                500
            );
        }
    }

    /**
     * Import tournaments from CSV/Excel file
     * Excludes: images, categories, rules, registration_steps, formats, faqs, tags
     * Uses recursive processing to handle large datasets
     */
    public function import(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Tournament bulk import process started...");
        try {
            $request->validate([
                'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
            ]);

            // Define fillable fields (excluding external table fields)
            // Only include fields that exist in Tournament model's fillable array
            $fillableFields = [
                'game_id',
                'alias',
                'name',
                'tournament_status_id',
                'currency',
                'tournament_link',
                'stream_type',
                'stream_link',
                'thumbnail',
                'team_size',
                'max_teams',
                'organizer_name',
                'organizer_email',
                'tagline',
                'prize',
                // 'prize_summary', // Removed from import
                // 'description', // Removed from import
                // 'format', // Removed from import
                'organizer_description',
                // 'organizer_avatar', // Not included in import (file upload)
                // 'list_view', 'detail_view', 'like' // Auto-managed fields
            ];

            // Define validation rules
            $validationRules = [
                'game_id' => 'required|uuid|exists:games,id',
                'alias' => 'required|string|max:50|unique:tournaments,alias',
                'name' => 'required|string|max:255',
                'tournament_status_id' => 'required|uuid|exists:tournament_statuses,id',
                'currency' => 'required|string|max:10',
                'team_size' => 'required|integer|min:1',
                'max_teams' => 'required|integer|min:1',
                'organizer_name' => 'required|string|max:255',
                'organizer_email' => 'required|email',
                'tournament_link' => 'nullable|url',
                'stream_type' => 'nullable|string|in:twitch,youtube,facebook,custom',
                'stream_link' => 'nullable|url',
                'thumbnail' => 'nullable|string',
                'tagline' => 'nullable|string',
                'prize' => 'nullable|string|max:100',
                'organizer_description' => 'nullable|string',
            ];

            // Process import using BulkImportService
            $result = $this->bulkImportService->import(
                $request->file('file'),
                Tournament::class,
                $fillableFields,
                $validationRules
            );

            Log::info(__METHOD__ . "(" . __LINE__ . "): Tournament bulk import completed", [
                'imported_count' => $result['imported_count'],
                'error_count' => $result['error_count']
            ]);

            if ($result['error_count'] > 0) {
                return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('tournament_import_completed_with_errors', 'messages'));
            }

            return ApiResponse::success($result, $this->translationService->getTranslationForApiResponse('tournament_import_success', 'messages'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Validation failed", ['errors' => $e->errors()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('tournament_import_failed', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Tournament import failed", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('tournament_import_failed', 'messages'), 500);
        }
    }

    /**
     * Register logged-in user for a solo tournament
     */
    public function registerSoloTournament($tournamentId, Request $request)
    {
        try {
            $user = $request->user('sanctum');

            if (!$user) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('unauthorized', 'messages'), 401);
            }

            // Check if tournament exists
            $tournament = Tournament::where('id', $tournamentId)
                ->whereNull('deleted_at')
                ->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            // Check if tournament is for teams (should not be)
            if ($tournament->is_for_teams) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_is_for_teams', 'messages') ?? 'This tournament is for teams only',
                    400
                );
            }

            // Check if registration already exists
            $existingRegistration = SoloTournamentRegistration::where('user_id', $user->id)
                ->where('tournament_id', $tournamentId)
                ->first();

            if ($existingRegistration) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('user_already_registered', 'messages') ?? 'You are already registered for this tournament',
                    409
                );
            }

            // Check if tournament has reached max players
            if ($tournament->max_players) {
                $currentPlayersCount = SoloTournamentRegistration::where('tournament_id', $tournamentId)->count();
                if ($currentPlayersCount >= $tournament->max_players) {
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('tournament_full', 'messages') ?? 'Tournament is full',
                        400
                    );
                }
            }

            // Create registration
            $registration = SoloTournamentRegistration::create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'tournament_id' => $tournamentId,
            ]);

            // Send email notification for successful registration (with ICS calendar attachment)
            if ($user->email) {
                try {
                    $icsContent = IcsGenerator::forTournament($tournament);
                    $attachments = [
                        [
                            'content' => $icsContent,
                            'filename' => 'tournament.ics',
                            'mime' => 'text/calendar',
                        ],
                    ];
                    $this->mailer->send($user->email, EmailTemplateConst::TEAM_NOTIFICATION, [
                        'user_name' => $user->name ?? 'User',
                        'team_name' => $tournament->name ?? 'Tournament',
                        'action' => 'tournament registration successful',
                        'message' => '<p>You have successfully registered for the tournament <strong>' . ($tournament->name ?? 'Tournament') . '</strong>. Good luck!</p><p>An event has been attached to this email so you can add it to your calendar.</p>',
                    ], $attachments);
                    Log::info(__METHOD__ . "(" . __LINE__ . "): Tournament registration success email sent with ICS.", [
                        'user_id' => $user->id,
                        'tournament_id' => $tournamentId,
                        'email' => $user->email
                    ]);
                } catch (\Throwable $e) {
                    Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to send tournament registration email.", [
                        'user_id' => $user->id,
                        'tournament_id' => $tournamentId,
                        'email' => $user->email,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            return ApiResponse::success(
                $registration,
                $this->translationService->getTranslationForApiResponse('registered_successfully', 'messages') ?? 'Successfully registered for tournament'
            );
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get paginated list of users registered for a solo tournament
     */
    public function getSoloTournamentParticipants($tournamentId, Request $request)
    {
        try {
            $perPage = $request->input('per_page', 15);
            $page = $request->input('page', 1);

            // Validate per_page
            if ($perPage > 100) {
                $perPage = 100;
            }

            // Check if tournament exists
            $tournament = Tournament::where('id', $tournamentId)
                ->whereNull('deleted_at')
                ->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            // Get paginated registrations with user data
            $registrations = SoloTournamentRegistration::with('user')
                ->where('tournament_id', $tournamentId)
                ->orderBy('created_at', 'desc')
                ->paginate($perPage, ['*'], 'page', $page);

            // Format the response - use getCollection() to get a collection instead of items()
            $users = $registrations->getCollection()->map(function ($registration) {
                $user = $registration->user;
                if (!$user) {
                    return null;
                }

                // Generate presigned URL for avatar
                $avatarUrl = null;
                if ($user->avatar) {
                    try {
                        $avatarUrl = $this->storage->presignedDownloadUrl(
                            $user->avatar,
                            config('app.aws_temp_url_expires')
                        );
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to generate presigned URL for user avatar.", [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return [
                    'id' => $user->id,
                    'name' => $user->name ?? null,
                    'username' => $user->username ?? null,
                    'avatar_url' => $avatarUrl,
                    'registered_at' => $registration->created_at?->toISOString(),
                ];
            })->filter(function ($user) {
                return $user !== null; // Filter out null users
            })->values();

            return ApiResponse::success([
                'data' => $users,
                'pagination' => [
                    'current_page' => $registrations->currentPage(),
                    'per_page' => $registrations->perPage(),
                    'total' => $registrations->total(),
                    'last_page' => $registrations->lastPage(),
                    'from' => $registrations->firstItem(),
                    'to' => $registrations->lastItem(),
                ],
                'tournament_id' => $tournamentId,
                'tournament_name' => $tournament->name,
                'total_participants' => $registrations->total(),
            ], $this->translationService->getTranslationForApiResponse('tournament_participants_fetched', 'messages') ?? 'Participants fetched successfully');
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get solo tournament leaderboard by score. Rank by points desc; same rank then by player name alphabetically.
     * Returns first 10 players by default. Query params: per_page (default 10, max 100), page.
     */
    public function soloLeaderboard($tournamentIdentifier, Request $request)
    {
        try {
            $query = Tournament::whereNull('deleted_at')
                ->where(function ($q) {
                    $q->where('is_for_teams', false)->orWhereNull('is_for_teams');
                });
            $this->applyTournamentIdentifierFilter($query, $tournamentIdentifier);
            $tournament = $query->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            $perPage = (int) $request->input('per_page', 10);
            $perPage = $perPage <= 0 ? 10 : min($perPage, 100);
            $page = (int) max(1, $request->input('page', 1));
            $offset = ($page - 1) * $perPage;

            $total = SoloTournamentPoints::where('tournament_id', $tournament->id)->count();

            $rows = SoloTournamentPoints::where('tournament_id', $tournament->id)
                ->orderByDesc('points')
                ->orderBy('player_name')
                ->offset($offset)
                ->limit($perPage)
                ->get();

            $rank = 0;
            $prevPoints = null;
            $leaderboard = $rows->map(function ($row, $index) use (&$rank, &$prevPoints, $offset) {
                if ($prevPoints === null || $row->points !== $prevPoints) {
                    $rank = $offset + $index + 1;
                }
                $prevPoints = $row->points;
                return [
                    'rank' => $rank,
                    'player_id' => $row->player_id,
                    'player_name' => $row->player_name,
                    'points' => (int) $row->points,
                ];
            })->values();
            return ApiResponse::success([
                'tournament_id' => $tournament->id,
                'tournament_name' => $tournament->name,
                'leaderboard' => $leaderboard,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
            ], $this->translationService->getTranslationForApiResponse('leaderboard_fetched', 'messages') ?? 'Leaderboard fetched');
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get teams tournament leaderboard by score. Rank by points desc; same rank then by team name alphabetically.
     * Returns first 10 teams by default. Query params: per_page (default 10, max 100), page.
     */
    public function teamsLeaderboard($tournamentIdentifier, Request $request)
    {
        try {
            $query = Tournament::whereNull('deleted_at')->where('is_for_teams', true);
            $this->applyTournamentIdentifierFilter($query, $tournamentIdentifier);
            $tournament = $query->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            $perPage = (int) $request->input('per_page', 10);
            $perPage = $perPage <= 0 ? 10 : min($perPage, 100);
            $page = (int) max(1, $request->input('page', 1));
            $offset = ($page - 1) * $perPage;

            $total = TeamTournamentPoints::where('tournament_id', $tournament->id)->count();

            $rows = TeamTournamentPoints::where('tournament_id', $tournament->id)
                ->orderByDesc('points')
                ->orderBy('team_name')
                ->offset($offset)
                ->limit($perPage)
                ->get();

            $rank = 0;
            $prevPoints = null;
            $leaderboard = $rows->map(function ($row, $index) use (&$rank, &$prevPoints, $offset) {
                if ($prevPoints === null || $row->points !== $prevPoints) {
                    $rank = $offset + $index + 1;
                }
                $prevPoints = $row->points;
                return [
                    'rank' => $rank,
                    'team_id' => $row->team_id,
                    'team_name' => $row->team_name,
                    'points' => (int) $row->points,
                ];
            })->values();
            return ApiResponse::success([
                'tournament_id' => $tournament->id,
                'tournament_name' => $tournament->name,
                'leaderboard' => $leaderboard,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
            ], $this->translationService->getTranslationForApiResponse('leaderboard_fetched', 'messages') ?? 'Leaderboard fetched');
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * GET: Check if logged-in user follows the tournament (by id or alias).
     * Returns { is_following: true|false }.
     */
    public function getTournamentFollowStatus(Request $request, string $tournamentIdentifier)
    {
        try {
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized', 'messages'),
                    401
                );
            }

            $tournament = Tournament::where('id', $tournamentIdentifier)
                ->orWhere('alias', $tournamentIdentifier)
                ->whereNull('deleted_at')
                ->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            $exists = TournamentFollow::where('user_id', $user->id)
                ->where('tournament_id', $tournament->id)
                ->exists();

            return ApiResponse::success([
                'is_following' => $exists,
                'tournament_id' => $tournament->id,
            ], $this->translationService->getTranslationForApiResponse('follow_status_fetched', 'messages') ?? 'Follow status fetched');
        } catch (Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * POST: Toggle follow/unfollow for the tournament (by id or alias).
     * If currently following -> unfollow; if not following -> follow.
     * Returns { is_following: true|false, followers_count: number }.
     */
    public function toggleTournamentFollow(Request $request, string $tournamentIdentifier)
    {
        try {
            $user = $request->user('sanctum');
            if (!$user) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('unauthorized', 'messages'),
                    401
                );
            }

            $tournament = Tournament::where('id', $tournamentIdentifier)
                ->orWhere('alias', $tournamentIdentifier)
                ->whereNull('deleted_at')
                ->first();

            if (!$tournament) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('tournament_not_found', 'messages') ?? 'Tournament not found',
                    404
                );
            }

            $existing = TournamentFollow::where('user_id', $user->id)
                ->where('tournament_id', $tournament->id)
                ->first();

            DB::beginTransaction();

            if ($existing) {
                $existing->delete();
                $status = false;
                $message = $this->translationService->getTranslationForApiResponse('tournament_unfollowed', 'messages') ?? 'Unfollowed';
            } else {
                TournamentFollow::create([
                    'id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'tournament_id' => $tournament->id,
                ]);
                $status = true;
                $message = $this->translationService->getTranslationForApiResponse('tournament_followed', 'messages') ?? 'Following';
            }

            DB::commit();

            $followersCount = TournamentFollow::where('tournament_id', $tournament->id)->count();

            Log::info(__METHOD__ . ": Tournament follow toggled", [
                'user_id' => $user->id,
                'tournament_id' => $tournament->id,
                'identifier' => $tournamentIdentifier,
                'is_following' => $status,
            ]);

            return ApiResponse::success([
                'is_following' => $status,
                'followers_count' => $followersCount,
                'tournament_id' => $tournament->id,
            ], $message);
        } catch (Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Get locale from Accept-Language header for API response translation (like BlogController).
     * Normalizes to 2-char code and falls back to 'en'.
     */
    private function getRequestLocale(Request $request): string
    {
        $header = $request->header('Accept-Language');
        if (!$header) {
            return config('translatable.default_locale', 'en');
        }
        $locale = strtolower(substr($header, 0, 2));
        // Accept 'cn' from frontend, normalize to ISO 639-1 'zh'
        if ($locale === 'cn') {
            return 'zh';
        }
        $supported = ['en', 'zh', 'de', 'fr', 'es', 'it', 'ro'];
        return in_array($locale, $supported) ? $locale : 'en';
    }

    /**
     * Sync AI translations for tournament base + registration_steps + formats + faqs.
     * Description uses preserve_html so HTML stays intact.
     * Only translates to locales provided by frontend via translate_locales.
     *
     * @param Tournament $tournament
     * @param array<string> $targetLocales Locales to translate to (from request translate_locales). Source 'en' is auto-included.
     * @param array{name?: string, tagline?: string, description?: string}|null $originalBaseFields For update: previous base values. Null = create.
     */
    private function syncTournamentTranslations(
        Tournament $tournament,
        array $targetLocales,
        ?array $originalBaseFields = null,
        array $originalRelatedFields = []
    ): void {
        // Normalize 'cn' to ISO 639-1 'zh' (frontend may send cn)
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        // 1. Tournament base – use getOriginal() to bypass Translatable getAttribute
        $baseFields = array_filter([
            'name' => $tournament->getOriginal('name') ?? $tournament->name ?? '',
            'tagline' => $tournament->getOriginal('tagline') ?? $tournament->tagline ?? '',
            'description' => $tournament->getOriginal('description') ?? $tournament->description ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (!empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $tournament,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => true, 'context' => 'tournament']
            );
        }

        // 2. Registration steps – use getOriginal() to bypass Translatable getAttribute
        // ($step->step_text returns translated value for request locale, not source DB value)
        foreach ($tournament->registrationSteps ?? [] as $step) {
            $stepText = $step->getOriginal('step_text') ?? $step->step_text ?? '';
            if ($stepText !== '') {
                Log::info(__METHOD__ . ": Step text - " . $stepText);
                $literals = $step->relationLoaded('translations') && $step->translations
                    ? ($step->translations->literals ?? [])
                    : [];
                $origStepFromRequestFlow = $originalRelatedFields['registration_steps'][$step->id] ?? null;
                $origStepFromLiterals = $literals['en']['step_text'] ?? null;
                $originalStepFields = null;
                if ($origStepFromRequestFlow !== null) {
                    $originalStepFields = ['step_text' => (string) $origStepFromRequestFlow];
                } elseif ($origStepFromLiterals !== null) {
                    $originalStepFields = ['step_text' => (string) $origStepFromLiterals];
                }
                $this->moduleTranslationService->syncTranslations(
                    $step,
                    ['step_text' => $stepText],
                    $targetLocales,
                    $originalStepFields,
                    ['preserve_html' => false, 'context' => 'tournament']
                );
            }
        }

        // 3. Formats – use getOriginal() to bypass Translatable getAttribute
        foreach ($tournament->formats ?? [] as $format) {
            $formatText = $format->getOriginal('format_text') ?? $format->format_text ?? '';
            if ($formatText !== '') {
                $formatLiterals = $format->relationLoaded('translations') && $format->translations
                    ? ($format->translations->literals ?? [])
                    : [];
                $origFormatFromRequestFlow = $originalRelatedFields['formats'][$format->id] ?? null;
                $origFormatFromLiterals = $formatLiterals['en']['format_text'] ?? null;
                $originalFormatFields = null;
                if ($origFormatFromRequestFlow !== null) {
                    $originalFormatFields = ['format_text' => (string) $origFormatFromRequestFlow];
                } elseif ($origFormatFromLiterals !== null) {
                    $originalFormatFields = ['format_text' => (string) $origFormatFromLiterals];
                }
                $this->moduleTranslationService->syncTranslations(
                    $format,
                    ['format_text' => $formatText],
                    $targetLocales,
                    $originalFormatFields,
                    ['preserve_html' => false, 'context' => 'tournament']
                );
            }
        }

        // 4. FAQs (question, answer) – preserve HTML for answer; use getOriginal() to bypass Translatable
        foreach ($tournament->faqs ?? [] as $faq) {
            $q = $faq->getOriginal('question') ?? $faq->question ?? '';
            $a = $faq->getOriginal('answer') ?? $faq->answer ?? '';
            if ($q !== '' || $a !== '') {
                $fields = array_filter(['question' => $q, 'answer' => $a], fn($v) => $v !== null && $v !== '');
                if (!empty($fields)) {
                    $faqLiterals = $faq->relationLoaded('translations') && $faq->translations
                        ? ($faq->translations->literals ?? [])
                        : [];
                    $literals = $faqLiterals['en'] ?? [];
                    $origFaqFromRequestFlow = $originalRelatedFields['faqs'][$faq->id] ?? null;
                    $originalFaqFields = null;
                    if (is_array($origFaqFromRequestFlow)) {
                        $originalFaqFields = [
                            'question' => $origFaqFromRequestFlow['question'] ?? null,
                            'answer' => $origFaqFromRequestFlow['answer'] ?? null,
                        ];
                    } elseif (!empty($literals)) {
                        $originalFaqFields = [
                            'question' => $literals['question'] ?? null,
                            'answer' => $literals['answer'] ?? null,
                        ];
                    }
                    $this->moduleTranslationService->syncTranslations(
                        $faq,
                        $fields,
                        $targetLocales,
                        $originalFaqFields,
                        ['preserve_html' => true, 'context' => 'tournament']
                    );
                }
            }
        }
    }
}
