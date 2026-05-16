<?php

namespace App\Http\Controllers\API\Podcast;

use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use App\Models\Podcast;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PodcastController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    // ─── Public ───────────────────────────────────────────────────────────────

    /**
     * GET  /podcast-creator/podcasts
     * GET  /admin/podcasts  (public listing, not adminIndex)
     * Public listing: approved + active only.
     * Filters: type, category_id, search, featured
     */
    public function index(Request $request)
    {
        try {
            $userId = auth('sanctum')->user()?->id;
            $query = Podcast::with(['translations', 'creator:id,name', 'categories'])
                ->withCount(['likes', 'comments'])
                ->published();

            if ($userId) {
                $query->withExists([
                    'likes as is_liked' => function ($q) use ($userId) {
                        $q->where('user_id', $userId);
                    }
                ]);
            }

            if ($request->filled('type')) {
                $query->ofType($request->type);
            }

            if ($request->filled('category_id')) {
                $query->inCategory($request->category_id);
            }

            if ($request->filled('search')) {
                $query->where(function ($q) use ($request) {
                    $q->where('title', 'like', "%{$request->search}%")
                        ->orWhere('description', 'like', "%{$request->search}%");
                });
            }

            if ($request->boolean('featured')) {
                $query->where('is_featured', true);
            }

            $podcasts = $query->latest()->paginate($request->get('per_page', 15));
            $podcasts->getCollection()->each->applyTranslations();

            return ApiResponse::success(
                $podcasts,
                $this->translationService->getTranslationForApiResponse('podcasts_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * GET  /podcast-creator/podcasts/{id}
     * GET  /admin/podcasts/{id}
     * Public: only published podcasts visible.
     * Admin / owner: any status visible.
     */
    public function show(Request $request, $id)
    {
        try {
            $userId = auth('sanctum')->user()?->id;
            $podcastQuery = Podcast::with([
                'translations',
                'creator:id,name',
                'categories.translations',
                'approvalLogs.reviewer:id,name',
            ])
                ->withCount(['likes', 'comments']);
            if ($userId) {
                $podcastQuery->withExists([
                    'likes as is_liked' => function ($q) use ($userId) {
                        $q->where('user_id', $userId);
                    }
                ]);
            }
            $podcast = $podcastQuery->findOrFail($id);

            $user    = $request->user();
            $isAdmin = $user?->isSuperAdmin();
            $isOwner = $user?->id === $podcast->created_by;

            if (! $podcast->isPublished() && ! $isAdmin && ! $isOwner) {
                return ApiResponse::error('Podcast not found', 404);
            }

            $podcast->load([
                'translations',
                'creator:id,name',
                'categories.translations',
                'approvalLogs.reviewer:id,name',
            ])->loadCount(['likes', 'comments']);

            $podcast->applyTranslations();

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Authenticated (podcast-creator) ─────────────────────────────────────

    /**
     * GET  /podcast-creator/my-podcasts
     * Authenticated user's own submissions — all statuses.
     */
    public function myPodcasts(Request $request)
    {
        try {
            $podcasts = Podcast::with(['translations', 'categories'])
                ->withCount(['likes', 'comments'])
                ->byCreator($request->user()->id)
                ->latest()
                ->paginate($request->get('per_page', 15));

            $podcasts->getCollection()->each->applyTranslations();

            return ApiResponse::success(
                $podcasts,
                $this->translationService->getTranslationForApiResponse('podcasts_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * POST  /podcast-creator/podcasts
     * POST  /admin/podcasts
     * Creator: always lands as pending, status is locked.
     * Admin: can optionally pass status on creation.
     */
    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $user    = $request->user();
            $isAdmin = $user->isSuperAdmin();

            $rules = [
                'title'          => 'required|string|max:255',
                'description'    => 'nullable|string|max:5000',
                'youtube_url'    => 'required|url|max:500',
                'type'           => ['required', Rule::in([Podcast::TYPE_VIDEO, Podcast::TYPE_LIVESTREAM])],
                'thumbnail_url'  => 'nullable|url|max:500',
                'category_ids'   => 'nullable|array',
                'category_ids.*' => 'uuid|exists:podcast_categories,id',
            ];

            // Only admin can set status directly on creation
            if ($isAdmin) {
                $rules['status'] = ['sometimes', Rule::in([
                    Podcast::STATUS_PENDING,
                    Podcast::STATUS_APPROVED,
                    Podcast::STATUS_REJECTED,
                ])];
            }

            $data = $request->validate($rules);

            $podcast = Podcast::create([
                'title'         => $data['title'],
                'description'   => $data['description'] ?? null,
                'youtube_url'   => $data['youtube_url'],
                'type'          => $data['type'],
                'thumbnail_url' => $data['thumbnail_url'] ?? null,
                'created_by'    => $user->id,
                'status'        => $isAdmin ? ($data['status'] ?? Podcast::STATUS_PENDING) : Podcast::STATUS_PENDING,
                'is_active'     => $isAdmin ? ($data['status'] === Podcast::STATUS_APPROVED) : false,
            ]);

            if (! empty($data['category_ids'])) {
                $podcast->categories()->sync($data['category_ids']);
            }

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast created', [
                'podcast_id' => $podcast->id,
                'created_by' => $user->id,
                'status'     => $podcast->status,
            ]);

            $podcast->load(['categories', 'creator:id,name']);

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_created', 'messages'),
                201
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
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
     * PUT  /podcast-creator/podcasts/{id}
     * PUT  /admin/podcasts/{id}
     * Creator: own podcast only, and only if pending or rejected.
     * Admin: any podcast, any status.
     */
    public function update(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);
            $user    = $request->user();
            $isAdmin = $user->isSuperAdmin();

            if (Gate::denies('update', $podcast)) {
                return ApiResponse::error('You are not authorized to update this podcast.', 403);
            }

            $rules = [
                'title'          => 'sometimes|string|max:255',
                'description'    => 'sometimes|nullable|string|max:5000',
                'youtube_url'    => 'sometimes|url|max:500',
                'type'           => ['sometimes', Rule::in([Podcast::TYPE_VIDEO, Podcast::TYPE_LIVESTREAM])],
                'thumbnail_url'  => 'sometimes|nullable|url|max:500',
                'category_ids'   => 'sometimes|nullable|array',
                'category_ids.*' => 'uuid|exists:podcast_categories,id',
            ];

            $data = $request->validate($rules);

            $podcast->update(collect($data)->except('category_ids')->toArray());

            TranslationHelper::updateLiteralsFromConfig($podcast, $request);

            if ($request->has('category_ids')) {
                $podcast->categories()->sync($data['category_ids'] ?? []);
            }

            // Creator editing a rejected podcast re-queues it for review
            if (! $isAdmin && $podcast->isRejected()) {
                $podcast->update(['status' => Podcast::STATUS_PENDING]);
            }

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast updated', [
                'podcast_id' => $podcast->id,
                'updated_by' => $user->id,
            ]);

            $podcast->load(['translations', 'categories', 'creator:id,name']);
            $podcast->applyTranslations();

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error('Validation failed', 422, $e->errors());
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
     * PUT  /podcast-creator/podcasts/{id}/translation
     * PUT  /admin/podcasts/{id}/translation
     * Same ownership rules as update().
     */
    public function updateTranslations(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if (Gate::denies('update', $podcast)) {
                return ApiResponse::error('You are not authorized to update this podcast.', 403);
            }

            $locale = App::getLocale();

            $data = $request->validate([
                'title'       => 'sometimes|string|max:255',
                'description' => 'sometimes|nullable|string|max:5000',
            ]);

            if (! empty($data)) {
                $translation = $podcast->translations()->firstOrCreate([], ['literals' => []]);
                $literals    = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $data);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $podcast->load('translations');
            $podcast->applyTranslations();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast translations updated', [
                'podcast_id' => $podcast->id,
                'locale'     => $locale,
                'fields'     => array_keys($data),
            ]);

            return ApiResponse::success(
                $podcast,
                $this->translationService->getTranslationForApiResponse('podcast_translations_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): Validation failed - ' . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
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
     * DELETE  /podcast-creator/podcasts/{id}
     * DELETE  /admin/podcasts/{id}
     * Creator: own podcasts only. Admin: any.
     */
    public function destroy(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $podcast = Podcast::findOrFail($id);

            if (Gate::denies('delete', $podcast)) {
                return ApiResponse::error('You are not authorized to delete this podcast.', 403);
            }

            $podcast->delete();

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast deleted', [
                'podcast_id' => $id,
                'deleted_by' => $request->user()->id,
            ]);

            return ApiResponse::success(
                null,
                $this->translationService->getTranslationForApiResponse('podcast_deleted', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Admin only ───────────────────────────────────────────────────────────

    /**
     * GET  /admin/podcasts
     * Full listing — all statuses, all creators, including soft-deleted.
     * Filters: status, type, creator_id, search
     */
    public function adminIndex(Request $request)
    {
        try {
            if ($request->boolean('dropdown')) {
                $podcasts = Podcast::select('id', 'title')->published()->latest()->get();
                return ApiResponse::success(
                    $podcasts,
                    $this->translationService->getTranslationForApiResponse('podcast_dropdown_fetched', 'messages')
                );
            }
            $query = Podcast::query()
                ->with(['translations', 'creator:id,name', 'categories', 'approvalLogs.reviewer:id,name'])
                ->withCount(['likes', 'comments']);

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('type')) {
                $query->ofType($request->type);
            }

            if ($request->filled('creator_id')) {
                $query->byCreator($request->creator_id);
            }

            if ($request->filled('search')) {
                $query->where(
                    fn($q) =>
                    $q->where('title', 'like', "%{$request->search}%")
                        ->orWhere('description', 'like', "%{$request->search}%")
                );
            }

            $podcasts = $query->latest()->paginate($request->get('per_page', 20));
            $podcasts->getCollection()->each->applyTranslations();

            return ApiResponse::success(
                $podcasts,
                $this->translationService->getTranslationForApiResponse('podcasts_fetched', 'messages')
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /**
     * GET  /podcast-creator/podcasts/{id}/related?page=1&per_page=10
     *
     * Fully public — no auth required, no admin/owner exceptions.
     * Source podcast must itself be published (approved + active).
     *
     * Result ordering strategy (tiered, NEVER empty as long as
     * any other published podcast exists):
     *
     *   Tier 1 — Podcasts sharing 2+ categories  (best match, top of list)
     *   Tier 2 — Podcasts sharing exactly 1 category
     *   Tier 3 — All remaining published podcasts (filler, newest first)
     *
     * Tiers are merged into one ordered ID list before paginating,
     * so page 1 always starts with the best matches and Tier 3
     * only appears once Tier 1 & 2 are exhausted.
     * A podcast never appears twice across tiers.
     */
    public function relatedPodcasts(Request $request, $id)
    {
        try {
            $podcast = Podcast::published()
                ->with('categories:id')
                ->findOrFail($id);

            $perPage = min((int) $request->input('per_page', 10), 50);
            $page    = max((int) $request->input('page', 1), 1);
            $offset  = ($page - 1) * $perPage;
            $userId  = auth('sanctum')->id();

            $categoryIds = $podcast->categories->pluck('id');

            // ── Tier 1 & 2: category-matched podcasts ─────────────────────────
            // One query handles both tiers — COUNT(pcp.category_id) DESC
            // naturally ranks 2+ matches above 1 match.
            if ($categoryIds->isNotEmpty()) {
                $matchedIds = Podcast::published()
                    ->select('podcasts.id')
                    ->join('podcast_category_pivot as pcp', 'pcp.podcast_id', '=', 'podcasts.id')
                    ->whereIn('pcp.category_id', $categoryIds)
                    ->where('podcasts.id', '!=', $id)
                    ->groupBy('podcasts.id')
                    ->orderByRaw('COUNT(pcp.category_id) DESC')
                    ->orderByDesc('podcasts.created_at') // tiebreaker: newest first
                    ->pluck('podcasts.id');
            } else {
                $matchedIds = collect();
            }

            // ── Tier 3: filler ────────────────────────────────────────────────
            // Any published podcast not already in Tier 1/2, newest first.
            // Ensures the response is never empty.
            $fillerIds = Podcast::published()
                ->select('podcasts.id')
                ->where('podcasts.id', '!=', $id)
                ->whereNotIn('podcasts.id', $matchedIds)
                ->orderByDesc('podcasts.created_at')
                ->pluck('podcasts.id');

            // ── Merge into one priority-ordered ID list ───────────────────────
            $allIds  = $matchedIds->merge($fillerIds);
            $total   = $allIds->count();

            // Slice only the IDs needed for this page
            $pageIds = $allIds->slice($offset, $perPage)->values();

            // ── Hydrate podcasts, preserving priority order ───────────────────
            if ($pageIds->isEmpty()) {
                $items = collect();
            } else {
                // FIELD() in ORDER BY preserves the exact priority ordering
                // established above after WHERE IN scatters the rows.
                $idsForField = $pageIds->map(fn($i) => "'$i'")->implode(',');

                $query = Podcast::published()
                    ->with(['translations', 'creator:id,name', 'categories:id,name,slug'])
                    ->withCount(['likes', 'comments'])
                    ->whereIn('podcasts.id', $pageIds)
                    ->orderByRaw("FIELD(podcasts.id, {$idsForField})");

                // is_liked only attached when a user is authenticated
                if ($userId) {
                    $query->withExists([
                        'likes as is_liked' => fn($q) => $q->where('user_id', $userId),
                    ]);
                }

                $items = $query->get();
                $items->each->applyTranslations();
            }

            // ── Build paginated response ──────────────────────────────────────
            $paginated = new \Illuminate\Pagination\LengthAwarePaginator(
                items: $items,
                total: $total,
                perPage: $perPage,
                currentPage: $page,
                options: ['path' => $request->url(), 'query' => $request->query()],
            );

            return ApiResponse::success(
                $paginated,
                $this->translationService->getTranslationForApiResponse('podcasts_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast not found', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
