<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\BlogCategory;
use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Services\TranslationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class BlogCategoryController extends Controller
{
    public function __construct(protected TranslationService $translationService) {}


    public function index(Request $request)
    {
        $request->validate([
            'per_page'  => 'sometimes|integer|min:1|max:100',
            'search'    => 'sometimes|string|max:255',
            'is_active' => 'sometimes|boolean',
            'slug'      => 'sometimes|string|exists:blog_categories,slug',
        ]);

        $categories = BlogCategory::with(['translations'])
            ->withCount('blogs')
            ->when($request->search,    fn($q) => $q->where('name', 'LIKE', "%{$request->search}%"))
            ->when(
                $request->has('is_active'),
                fn($q) => $q->where('is_active', $request->boolean('is_active'))
            )
            ->when($request->slug, function ($q) use ($request) {
                $q->where('slug', $request->slug);
            })
            ->orderBy('name')
            ->paginate($request->per_page ?? 20);

        // Apply translations on collection
        $categories->getCollection()->transform(function ($category) {
            $category->applyTranslations();
            return $category;
        });


        return ApiResponse::success(
            $categories,
            $this->translationService->getTranslationForApiResponse('categories_fetched', 'messages')
        );
    }

    public function show($id)
    {
        try {
            if (!Str::isUuid((string) $id)) {
                return ApiResponse::error('Invalid category id', 422);
            }

            $category = BlogCategory::withCount('blogs')->findOrFail($id);
            $category->applyTranslations();

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('category_fetched', 'messages')
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Category not found', 404);
        } catch (\Throwable $e) {
            Log::error('Blog category show failed.', ['error' => $e->getMessage(), 'category_id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    public function store(Request $request)
    {
        try {
            $data = $request->validate([
                'name'        => 'required|string|max:255|unique:blog_categories,name',
                'description' => 'nullable|string|max:500',
                'is_active'   => 'sometimes|boolean',
            ]);

            $category = BlogCategory::create([
                'name'        => $data['name'],
                'slug'        => Str::slug($data['name']),
                'description' => $data['description'] ?? null,
                'is_active'   => $data['is_active'] ?? true,
            ]);

            Log::info('Blog category created.', ['category_id' => $category->id]);

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('category_created', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            Log::error('Blog category store failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $category = BlogCategory::findOrFail($id);

            $data = $request->validate([
                'name'        => "required|string|max:255|unique:blog_categories,name,{$category->id}",
                'description' => 'nullable|string|max:500',
                'is_active'   => 'sometimes|boolean',
            ]);

            $category->update([
                'name'        => $data['name'],
                'slug'        => Str::slug($data['name']),
                'description' => $data['description'] ?? $category->description,
                'is_active'   => $data['is_active'] ?? $category->is_active,
            ]);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($category, $request);

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('category_updated', 'messages')
            );
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Category not found', 404);
        } catch (\Throwable $e) {
            Log::error('Blog category update failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function destroy($id)
    {
        try {
            $category = BlogCategory::withCount('blogs')->findOrFail($id);

            // ✅ Prevent deleting a category that still has blogs assigned
            if ($category->blogs_count > 0) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('category_has_blogs', 'messages'),
                    422
                );
            }

            $category->delete();

            Log::info('Blog category deleted.', ['category_id' => $id]);

            return ApiResponse::success(
                [],
                $this->translationService->getTranslationForApiResponse('category_deleted', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error('Blog category delete failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function toggleActive($id)
    {
        try {
            $category = BlogCategory::findOrFail($id);
            $category->update(['is_active' => !$category->is_active]);

            return ApiResponse::success(
                $category,
                $this->translationService->getTranslationForApiResponse('category_updated', 'messages')
            );
        } catch (\Throwable $e) {
            Log::error('Blog category toggle failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations");

        try {
            DB::beginTransaction();

            $category = BlogCategory::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
                'description' => 'sometimes|string|max:500',
            ]);

            // Only update translatable fields
            $baseFields = array_intersect_key($data, array_flip(['name', 'description']));
            if (!empty($baseFields)) {
                $translation = $category->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload translation relation
            $category->load('translations');

            $category = TranslationHelper::applyToModels($category);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Blog category translations updated", [
                'category_id' => $category->id,
                'locale' => $locale,
                'fields' => $data
            ]);

            return ApiResponse::success($category, $this->translationService->getTranslationForApiResponse('category_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Blog category not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
