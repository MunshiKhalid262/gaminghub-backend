<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use App\Models\FeaturedCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\ModuleTranslationService;

class FeaturedCategoryController extends Controller
{
    public function __construct(
        protected ModuleTranslationService $moduleTranslationService
    ) {}

    public function index(Request $request)
    {
        try {
            $categories = FeaturedCategory::query()
                ->with('translations')
                ->orderBy('name')
                ->get(['id', 'name', 'slug']);

            $categories->each->applyTranslations();
            return ApiResponse::success($categories, 'Featured categories fetched successfully.');
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Fetch featured categories failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();
            $data = $request->validate([
                'name' => 'required|string|max:255|unique:featured_categories,name',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
            ]);

            $category = FeaturedCategory::create([
                'name' => $data['name'],
                'slug' => Str::slug($data['name']),
            ]);

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $translateLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $translateLocales);
                $translateLocales = array_values(array_unique(array_merge(['en'], $translateLocales)));

                $sourceFields = array_filter([
                    'name' => $category->getOriginal('name') ?? $category->name ?? '',
                ], fn($v) => $v !== null && $v !== '');

                if (!empty($sourceFields)) {
                    $this->moduleTranslationService->syncTranslations(
                        $category,
                        $sourceFields,
                        $translateLocales,
                        null,
                        ['preserve_html' => false, 'context' => 'featured_category']
                    );
                }
            }

            DB::commit();

            $category->load('translations');
            $category = TranslationHelper::applyToModels($category);
            $category->setAttribute('translated_languages', $category->getAvailableTranslationLocales());

            return ApiResponse::success($category, 'Featured category created successfully.', 201);
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ': Create featured category failed.', ['error' => $e->getMessage()]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }

    public function show(string $id)
    {
        try {
            $category = FeaturedCategory::query()->with('translations')->findOrFail($id);
            $category = TranslationHelper::applyToModels($category);
            $category->setAttribute('translated_languages', $category->getAvailableTranslationLocales());
            return ApiResponse::success($category, 'Featured category fetched successfully.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Featured category not found.', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Show featured category failed.', ['error' => $e->getMessage(), 'id' => $id]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }

    public function update(Request $request, string $id)
    {
        try {
            DB::beginTransaction();
            $category = FeaturedCategory::query()->with('translations')->findOrFail($id);
            $originalBaseFields = [
                'name' => $category->getOriginal('name') ?? '',
            ];

            $data = $request->validate([
                'name' => 'required|string|max:255|unique:featured_categories,name,' . $category->id,
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
            ]);

            $category->update([
                'name' => $data['name'],
                'slug' => Str::slug($data['name']),
            ]);

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $translateLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $translateLocales);
                $translateLocales = array_values(array_unique(array_merge(['en'], $translateLocales)));

                $sourceFields = array_filter([
                    'name' => $category->getOriginal('name') ?? $category->name ?? '',
                ], fn($v) => $v !== null && $v !== '');

                if (!empty($sourceFields)) {
                    $this->moduleTranslationService->syncTranslations(
                        $category,
                        $sourceFields,
                        $translateLocales,
                        $originalBaseFields,
                        ['preserve_html' => false, 'context' => 'featured_category']
                    );
                }
            }

            DB::commit();

            $category->load('translations');
            $category = TranslationHelper::applyToModels($category);
            $category->setAttribute('translated_languages', $category->getAvailableTranslationLocales());

            return ApiResponse::success($category, 'Featured category updated successfully.');
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            DB::rollBack();
            return ApiResponse::error('Featured category not found.', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ': Update featured category failed.', ['error' => $e->getMessage(), 'id' => $id]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }

    /**
     * Update translations for a single locale (Accept-Language).
     * Does not mutate base table fields; only updates translations.literals[locale].
     */
    public function updateTranslations(Request $request, string $id)
    {
        try {
            DB::beginTransaction();

            $category = FeaturedCategory::with('translations')->findOrFail($id);
            $locale = App::getLocale();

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

            return ApiResponse::success($category, 'Featured category translations updated successfully.');
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Featured category not found.', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ': Update featured category translations failed.', [
                'error' => $e->getMessage(),
                'id' => $id,
            ]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }

    public function destroy(string $id)
    {
        try {
            $category = FeaturedCategory::query()->findOrFail($id);
            $category->delete();

            return ApiResponse::success(null, 'Featured category deleted successfully.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ApiResponse::error('Featured category not found.', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Delete featured category failed.', ['error' => $e->getMessage(), 'id' => $id]);
            return ApiResponse::error('Something went wrong.', 500);
        }
    }
}

