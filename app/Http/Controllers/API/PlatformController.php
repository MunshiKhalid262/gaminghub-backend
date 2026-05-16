<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Platform;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use App\Services\TranslationService;
use Illuminate\Support\Facades\Log;

class PlatformController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }
    public function index()
    {
        try {
            $platforms = Platform::with('translations')->select('id', 'name')->orderBy('name')->get()->each->applyTranslations();
            return ApiResponse::success($platforms, $this->translationService->getTranslationForApiResponse('platforms_fetched', 'messages'));
        } catch (\Exception $e) {
            Log::error('Get platforms error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:platforms,name'
        ]);

        $platform = Platform::create($data);
        return ApiResponse::success($platform, $this->translationService->getTranslationForApiResponse('platform_created', 'messages'));
    }

    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering update");

        try {
            DB::beginTransaction();

            $platform = Platform::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:platforms,name,' . $platform->id,
            ]);

            // Update base fields
            $platform->update($data);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($platform, $request);

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Platform updated successfully", [
                'platform_id' => $platform->id,
                'data' => $data,
            ]);

            return ApiResponse::success($platform, $this->translationService->getTranslationForApiResponse('platform_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Platform not found', 404);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $platform = Platform::findOrFail($id);
            $activeGamesCount = $platform->games()
                ->where('active', true)
                ->count();
            // warning phase
            if ($activeGamesCount > 0 && !$request->force_delete) {
                return ApiResponse::error(
                    "This platform is assigned to {$activeGamesCount} active games.",
                    409,
                    [
                        'requires_confirmation' => true,
                        'active_games_count' => $activeGamesCount
                    ]
                );
            }
            $platform->delete();
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('platform_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Platform not found', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations");

        try {
            DB::beginTransaction();

            $platform = Platform::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
            ]);

            // Only update translatable fields
            $baseFields = array_intersect_key($data, array_flip(['name']));
            if (!empty($baseFields)) {
                $translation = $platform->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload translation relation
            $platform->load('translations');

            $platform = TranslationHelper::applyToModels($platform);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Platform translations updated", [
                'platform_id' => $platform->id,
                'locale' => $locale,
                'fields' => $data
            ]);

            return ApiResponse::success($platform, $this->translationService->getTranslationForApiResponse('platform_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Platform not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
