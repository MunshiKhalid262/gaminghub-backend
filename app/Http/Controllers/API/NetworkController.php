<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Network;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use App\Services\TranslationService;

class NetworkController extends Controller
{
    protected TranslationService $translationService;

    public function __construct(TranslationService $translationService)
    {
        $this->translationService = $translationService;
    }
    public function index()
    {
        try {
            $networks = Network::with('translations')->select('id', 'name', 'image')->orderBy('name')->get()->each->applyTranslations();
            return ApiResponse::success($networks, $this->translationService->getTranslationForApiResponse('networks_fetched', 'messages'));
        } catch (\Exception $e) {
            \Log::error('Get networks error: ' . $e->getMessage());
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:networks,name',
            'image' => 'nullable|string'
        ]);

        $network = Network::create($data);
        return ApiResponse::success($network, $this->translationService->getTranslationForApiResponse('network_created', 'messages'));
    }

    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering update");

        try {
            $network = Network::findOrFail($id);

            $data = $request->validate([
                'name' => 'sometimes|string|max:255|unique:networks,name,' . $network->id
            ]);

            // Update base fields
            $network->update($data);

            // Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($network, $request);
            DB::commit();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Network updated successfully", [
                'network_id' => $network->id,
                'data' => $data,
            ]);

            return ApiResponse::success($network, $this->translationService->getTranslationForApiResponse('network_updated', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Network not found', 404);
        } catch (ValidationException $e) {
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (\Exception $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $network = Network::findOrFail($id);
            $activeGamesCount = $network->games()
                ->where('active', true)
                ->count();

            // warning phase
            if ($activeGamesCount > 0 && !$request->force_delete) {
                return ApiResponse::error(
                    "This network is assigned to {$activeGamesCount} active games.",
                    409,
                    [
                        'requires_confirmation' => true,
                        'active_games_count' => $activeGamesCount
                    ]
                );
            }
            $network->delete();
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('network_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Network not found', 404);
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

            $network = Network::findOrFail($id);

            $locale = App::getLocale(); // middleware ensures locale is set

            $data = $request->validate([
                'name' => 'sometimes|string|max:255',
            ]);

            // Only update translatable fields
            $baseFields = array_intersect_key($data, array_flip(['name']));
            if (!empty($baseFields)) {
                $translation = $network->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload translation relation
            $network->load('translations');

            $tournament = TranslationHelper::applyToModels($network);

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Network translations updated", [
                'network_id' => $network->id,
                'locale' => $locale,
                'fields' => $data
            ]);

            return ApiResponse::success($network, $this->translationService->getTranslationForApiResponse('network_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error('Validation failed', 422, $e->errors());
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error('Network not found', 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
