<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAwardCategoryRequest;
use App\Http\Requests\AssignNomineesRequest;
use App\Http\Requests\DeclareWinnerRequest;
use App\Services\AwardService;
use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Http\Requests\UpdateAwardCategoryRequest;
use App\Models\AwardCategory;
use App\Models\AwardVote;
use Illuminate\Http\JsonResponse;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AwardAdminController extends Controller
{
    public function __construct(
        private readonly AwardService $awardService
    ) {}

    public function indexCategory(): JsonResponse
    {
        try {
            $categories = AwardCategory::with('translations')->get()->each->applyTranslations();

            return ApiResponse::success(
                $categories,
                'Award categories retrieved successfully.',
                200
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to retrieve categories.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function storeCategory(StoreAwardCategoryRequest $request): JsonResponse
    {
        try {
            $category = $this->awardService->createCategory($request->validated());

            return ApiResponse::success(
                $category,
                'Award category created successfully.',
                201
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to create category.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function updateCategory(UpdateAwardCategoryRequest $request, string $id): JsonResponse
    {
        try {
            $category = $this->awardService->updateCategory(
                $id,
                $request->validated()
            );

            return ApiResponse::success(
                $category,
                'Award category updated successfully.'
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Award category not found', 404);
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to update category.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function deleteCategory(string $id): JsonResponse
    {
        try {
            $this->awardService->deleteCategory($id);

            return ApiResponse::success(
                [],
                'Award category deleted successfully.',
                200
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Award category not found', 404);
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to delete category.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function getCategory(string $id): JsonResponse
    {
        try {
            $category = AwardCategory::with('translations')->findOrFail($id);
            $category->applyTranslations();

            return ApiResponse::success(
                $category,
                'Award category retrieved successfully.',
                200
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Award category not found', 404);
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to retrieve category.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function assignNominees(AssignNomineesRequest $request): JsonResponse
    {
        try {
            $this->awardService->assignNominees(
                $request->validated('category_id'),
                $request->validated('reference_type'),
                $request->validated('reference_ids')
            );

            return ApiResponse::success(
                [],
                'Nominees assigned successfully.',
                200
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to assign nominees.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function declareWinner(DeclareWinnerRequest $request): JsonResponse
    {
        try {
            $this->awardService->declareWinner(
                $request->validated('category_id'),
                $request->validated('nominee_id'),
                $request->validated('action') ?? 'declare'
            );

            return ApiResponse::success(
                [],
                'Winner action completed successfully.',
                200
            );
        } catch (Exception $e) {
            return ApiResponse::error(
                'Failed to process winner.',
                500,
                ['exception' => $e->getMessage()]
            );
        }
    }

    public function updateTranslations(Request $request, string $id): JsonResponse
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations");

        try {
            DB::beginTransaction();

            $category = AwardCategory::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
            ]);

            $baseFields = array_intersect_key($data, array_flip(['name']));
            if (!empty($baseFields)) {
                $translation = $category->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $category->load('translations');
            $category = TranslationHelper::applyToModels($category);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : AwardCategory translations updated", [
                'category_id' => $category->id,
                'locale'      => $locale,
                'fields'      => $data,
            ]);

            return ApiResponse::success(
                $category,
                'Translations updated successfully.',
            );
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Award category not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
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
                                    \App\Models\ForumTopic::class => ['translations', 'images'],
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
}
