<?php

namespace App\Http\Controllers\API\Podcast;

use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use App\Models\PodcastCategory;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PodcastCategoryController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }

    // ─── Public ───────────────────────────────────────────────────────────────

    /**
     * GET  /podcast-creator/podcast-categories
     * GET  /admin/podcast-categories
     * List all categories (with podcast count).
     */
    public function index()
    {
        try {
            $categories = PodcastCategory::with('translations')
                ->withCount('podcasts')
                ->orderBy('name')
                ->get()
                ->each->applyTranslations();

            return ApiResponse::success(
                $categories,
                $this->translationService->getTranslationForApiResponse('podcast_categories_fetched', 'messages')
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
     * GET  /podcast-creator/podcast-categories/{category}
     * GET  /admin/podcast-categories/{category}
     */
    public function show($id)
    {
        try {
            $category = PodcastCategory::with('translations')
                ->withCount('podcasts')
                ->findOrFail($id);

            $category->applyTranslations();

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('podcast_category_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast category not found', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // ─── Admin only ───────────────────────────────────────────────────────────

    /**
     * POST  /admin/podcast-categories
     */
    public function store(Request $request)
    {
        try {
            DB::beginTransaction();

            $data = $request->validate([
                'name' => 'required|string|max:100|unique:podcast_categories,name',
                'slug' => 'nullable|string|max:120|unique:podcast_categories,slug',
            ]);

            $data['slug'] = $data['slug'] ?? Str::slug($data['name']);
            $category = PodcastCategory::create($data);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast category created', [
                'category_id' => $category->id,
                'name'        => $category->name,
            ]);

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('podcast_category_created', 'messages'),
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
     * PUT  /admin/podcast-categories/{category}
     */
    public function update(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $category = PodcastCategory::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:100|unique:podcast_categories,name,' . $category->id,
                'slug' => 'sometimes|string|max:120|unique:podcast_categories,slug,' . $category->id,
            ]);

            $data['slug'] = $data['slug'] ?? Str::slug($data['name'] ?? $category->name);
            $category->update($data);

            TranslationHelper::updateLiteralsFromConfig($category, $request);

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast category updated', [
                'category_id' => $category->id,
                'data'        => $data,
            ]);

            return ApiResponse::success(
                $category->fresh(),
                $this->translationService->getTranslationForApiResponse('podcast_category_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast category not found', 404);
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
     * PUT  /admin/podcast-categories/{category}/translation
     */
    public function updateTranslations(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $category = PodcastCategory::findOrFail($id);
            $locale   = App::getLocale();

            $data = $request->validate([
                'name' => 'sometimes|string|max:100',
            ]);

            if (! empty($data)) {
                $translation = $category->translations()->firstOrCreate([], ['literals' => []]);
                $literals    = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $data);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $category->load('translations');
            $category->applyTranslations();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast category translation updated', [
                'category_id' => $category->id,
                'locale'      => $locale,
                'fields'      => $data,
            ]);

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('podcast_category_translations_updated', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast category not found', 404);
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
     * DELETE  /admin/podcast-categories/{category}
     */
    public function destroy($id)
    {
        try {
            DB::beginTransaction();

            $category = PodcastCategory::findOrFail($id);

            // Detach all podcasts before deleting the category
            $category->podcasts()->detach();
            $category->delete();

            DB::commit();

            Log::info(__METHOD__ . '(' . __LINE__ . '): Podcast category deleted', [
                'category_id' => $id,
            ]);

            return ApiResponse::success(
                null,
                $this->translationService->getTranslationForApiResponse('podcast_category_deleted', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Podcast category not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . '(' . __LINE__ . '): ' . $e->getMessage());
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
