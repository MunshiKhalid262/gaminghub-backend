<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\Genre;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use App\Services\TranslationService;
use Log;

class GenreController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }
    public function index()
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch genres process started...");
        try {
            $genres = Genre::with('translations')->select('id', 'name')->orderBy('name')->get()->each->applyTranslations();
            Log::info(__METHOD__ . "(" . __LINE__ . "): All genres fetched successfully.");
            return ApiResponse::success($genres, $this->translationService->getTranslationForApiResponse('genres_fetched', 'messages'));
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch genres failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:genres,name',
            'image' => 'nullable|string'
        ]);

        $genre = Genre::create($data);
        return ApiResponse::success($genre, $this->translationService->getTranslationForApiResponse('genre_created', 'messages'));
    }

    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering update");

        try {
            DB::beginTransaction();

            $genre = Genre::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:genres,name,' . $genre->id
            ]);

            // Update base fields
            $genre->update($data);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($genre, $request);

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Genre updated successfully", [
                'genre_id' => $genre->id,
                'data' => $data,
            ]);

            return ApiResponse::success($genre, $this->translationService->getTranslationForApiResponse('genre_updated', 'messages'));

        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Genre not found', 404);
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
            $genre = Genre::findOrFail($id);
            $activeGamesCount = $genre->games()->count();
            // warning phase
            if ($activeGamesCount > 0 && !$request->force_delete) {
                return ApiResponse::error(
                    "This genre is assigned to {$activeGamesCount} active games.",
                    409,
                    [
                        'requires_confirmation' => true,
                        'active_games_count' => $activeGamesCount
                    ]
                );
            }
            $genre->delete();
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('genre_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Genre not found', 404);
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

            $genre = Genre::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
            ]);

            // Only update translatable fields
            $baseFields = array_intersect_key($data, array_flip(['name']));
            if (!empty($baseFields)) {
                $translation = $genre->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload translation relation
            $genre->load('translations');

            $genre = TranslationHelper::applyToModels($genre);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Genre translations updated", [
                'genre_id' => $genre->id,
                'locale' => $locale,
                'fields' => $data
            ]);

            return ApiResponse::success($genre, $this->translationService->getTranslationForApiResponse('genre_translations_updated', 'messages'));

        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Genre not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }



}
