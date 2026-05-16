<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\CastVoteRequest;
use App\Models\AwardCategory;
use App\Services\AwardService;
use App\Helpers\ApiResponse;
use App\Models\AwardVote;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Exception;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Log;

class AwardPublicController extends Controller
{
    public function __construct(
        private readonly AwardService $awardService
    ) {}

    public function getActiveCategories(): JsonResponse
    {
        try {
            $categories = AwardCategory::where('visibility_start_date', '<=', now())
                ->where('visibility_end_date', '>=', now())
                ->get()->each->applyTranslations();

            return ApiResponse::success(
                $categories,
                'Active categories retrieved.',
                200
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to retrieve active categories.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function getCategoryNominees(string $categoryId): JsonResponse
    {
        try {
            $category = AwardCategory::with([
                'translations',
                'nominees' => function ($query) {
                    $query->orderByDesc('vote_count')
                        ->with([
                            'reference' => function (MorphTo $morphTo) {
                                $morphTo->morphWith([
                                    \App\Models\Blog::class => ['translations', 'images'],
                                    \App\Models\Game::class => ['translations', 'images'],
                                    \App\Models\Tournament::class => ['translations', 'images'],
                                    \App\Models\ForumTopic::class => ['images'],
                                    \App\Models\ContentItem::class => ['translations', 'media'],
                                    \App\Models\Podcast::class => ['translations'],
                                ]);
                            }
                        ]);
                }
            ])->findOrFail($categoryId);

            // Apply category translations
            $category->applyTranslations();

            $category->nominees->each(function ($nominee) {
                $reference = $nominee->reference;

                if (
                    $reference &&
                    method_exists($reference, 'applyTranslations') &&
                    $reference->relationLoaded('translations') &&
                    $reference->translations
                ) {
                    $reference->applyTranslations();
                }
            });

            // Get user votes
            $user = auth('sanctum')->user();

            $votedNomineeIds = $user
                ? AwardVote::where('user_id', $user->id)
                ->where('category_id', $categoryId)
                ->pluck('nominee_id')
                : collect();

            // Correct voted flag
            $category->voted = $votedNomineeIds->isNotEmpty();

            // Mark nominees
            $category->nominees->each(function ($nominee) use ($votedNomineeIds) {
                $nominee->already_voted = $votedNomineeIds->contains($nominee->id);
            });

            return ApiResponse::success(
                $category,
                'Category nominees retrieved.',
                200
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return ApiResponse::error('Award category not found.', 404);
        } catch (\Exception $e) {
            return ApiResponse::error(
                'Failed to retrieve category nominees.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function submitVote(CastVoteRequest $request): JsonResponse
    {
        try {
            $this->awardService->castVote(
                Auth::id(),
                $request->validated('category_id'),
                $request->validated('nominee_id')
            );

            return ApiResponse::success(
                [],
                'Your vote has been recorded successfully.',
                200
            );
        } catch (LogicException $e) {
            // Catch specific business logic exceptions (e.g., already voted, closed)
            return ApiResponse::error(
                $e->getMessage(),
                400
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'An unexpected error occurred while casting your vote.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }
}
