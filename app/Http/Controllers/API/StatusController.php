<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Status;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\App;
use App\Services\TranslationService;
use Log;

class StatusController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }
    /**
     * Get all game statuses (excluding Approval Required).
     */
    public function index()
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetch statuses process started...");
        try {
            $statuses = Status::with('translations')
                // ->where('name', '!=', 'Admin Approval Required')
                ->orderBy('name')
                ->get()
                ->each->applyTranslations();
            Log::info(__METHOD__ . "(" . __LINE__ . "): All statuses fetched successfully.");
            return ApiResponse::success($statuses, $this->translationService->getTranslationForApiResponse('statuses_retrieved', 'messages'));
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Fetch statuses failed with exception.", ['error' => $e->getMessage(),]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:statuses,name'
        ]);

        $status = Status::create($data);
        return ApiResponse::success($status, $this->translationService->getTranslationForApiResponse('status_created', 'messages'));
    }

    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering update");

        try {
            DB::beginTransaction();

            $status = Status::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:statuses,name,' . $status->id,
            ]);

            // Update base fields
            $status->update($data);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($status, $request);

            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Status updated successfully", [
                'status_id' => $status->id,
                'data' => $data,
            ]);

            return ApiResponse::success($status, $this->translationService->getTranslationForApiResponse('status_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Status not found', 404);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations");

        try {
            DB::beginTransaction();

            $status = Status::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
            ]);

            // Only update translatable fields
            $baseFields = array_intersect_key($data, array_flip(['name']));
            if (!empty($baseFields)) {
                $translation = $status->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload translation relation
            $status->load('translations');

            $status = TranslationHelper::applyToModels($status);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Status translations updated", [
                'status_id' => $status->id,
                'locale' => $locale,
                'fields' => $data
            ]);

            return ApiResponse::success($status, $this->translationService->getTranslationForApiResponse('status_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Status not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $status = Status::findOrFail($id);
            $activeGamesCount = $status->games()
                ->where('active', true)
                ->count();

            // warning phase
            if ($activeGamesCount > 0 && !$request->force_delete) {
                return ApiResponse::error(
                    "This status is assigned to {$activeGamesCount} active games.",
                    409,
                    [
                        'requires_confirmation' => true,
                        'active_games_count' => $activeGamesCount
                    ]
                );
            }
            $status->delete();
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('status_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Status not found', 404);
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }   
}
