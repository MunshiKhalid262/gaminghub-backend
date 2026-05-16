<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Achievement;
use App\Helpers\ApiResponse;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\ModuleTranslationService;
use Illuminate\Support\Facades\{DB, App, Log};
use Illuminate\Validation\{ValidationException, Rule};
use Illuminate\Database\Eloquent\ModelNotFoundException;

class AchievementController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected ModuleTranslationService $moduleTranslationService;

    public function __construct(
        S3StorageService $storage,
        TranslationService $translationService,
        ModuleTranslationService $moduleTranslationService
    ) {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->moduleTranslationService = $moduleTranslationService;
    }

    // -------------------------------------------------------------------------
    // LIST
    // -------------------------------------------------------------------------

    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching achievement list...");

        try {
            $request->validate([
                'per_page'    => 'sometimes|integer|min:1|max:100',
                'page'        => 'sometimes|integer|min:1',
                'search'      => 'sometimes|string|max:255',
                'module'      => 'sometimes|string|max:100',
                'action_type' => 'sometimes|string|max:100',
                'is_active'   => 'sometimes|boolean',
            ]);

            $query = Achievement::query();

            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('description', 'LIKE', "%{$search}%")
                        ->orWhere('code', 'LIKE', "%{$search}%");
                });
            }

            if ($request->filled('module')) {
                $query->where('module', $request->module);
            }

            if ($request->filled('action_type')) {
                $query->where('action_type', $request->action_type);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            $perPage = $request->get('per_page', 10);
            $achievements = $query->orderByDesc('created_at')->orderBy('id', 'desc')->paginate($perPage);

            $achievements->getCollection()->transform(function (Achievement $achievement) {
                $achievement->applyTranslations();
                $achievement->icon =  $this->iconToPresignedUrl($achievement->icon);

                return $achievement;
            });

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement list fetched.", [
                'count' => $achievements->total(),
            ]);

            return ApiResponse::success(
                $achievements,
                $this->translationService->getTranslationForApiResponse('achievement_list_fetched', 'messages')
            );
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed.", ['errors' => $e->errors()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch achievement list.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // SHOW
    // -------------------------------------------------------------------------

    public function show($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching achievement details for ID: " . $id);

        try {
            $achievement = Achievement::findOrFail($id);
            $achievement->applyTranslations();
            $achievement->setAttribute('translated_languages', $achievement->getAvailableTranslationLocales());
            $achievement->icon =  $this->iconToPresignedUrl($achievement->icon);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement fetched.", ['id' => $id]);

            return ApiResponse::success(
                $achievement,
                $this->translationService->getTranslationForApiResponse('achievement_details_fetched', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Achievement not found.", ['id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('achievement_not_found', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch achievement.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // STORE
    // -------------------------------------------------------------------------

    public function store(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . "): Entering Achievement store");

        try {
            $data = $request->validate([
                'code'        => 'required|string|max:100|unique:achievements,code',
                'name'        => 'required|string|max:255',
                'description' => 'nullable|string',
                'module'      => 'required|string|in:creator,podcast,author,mission,league,level',
                'action_type' => [
                    'required',
                    'string',
                    function ($attribute, $value, $fail) use ($request) {
                        $this->validateModuleActionType($request->module, $value, $fail);
                    },
                ],
                'threshold'   => $this->thresholdRule($request->module, $request->action_type),
                'ref_id'      => $this->refIdRule($request->module),
                'ref_type'    => $this->refTypeRule($request->module),
                'points'      => 'required|integer|min:0',
                'icon'        => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'is_active'   => 'boolean',
                // 'translate_locales'   => 'nullable|array',
                // 'translate_locales.*' => 'string|max:200',
            ]);

            DB::beginTransaction();

            $iconKey = null;
            if ($request->hasFile('icon')) {
                $iconKey = $this->storage->putFile('achievements', $request->file('icon'));
            }

            $achievement = Achievement::create([
                'code'        => $data['code'],
                'name'        => $data['name'],
                'description' => $data['description'] ?? null,
                'module'      => $data['module'],
                'action_type' => $data['action_type'],
                'threshold'   => $data['threshold'] ?? null,
                'ref_id'      => $data['ref_id'] ?? null,
                'ref_type'    => $data['ref_type'] ?? null,
                'points'      => $data['points'],
                'icon'        => $iconKey,
                'is_active'   => $data['is_active'] ?? true,
            ]);

            // $translateLocales = $data['translate_locales'] ?? [];
            // if (!empty($translateLocales)) {
            //     $this->syncAchievementTranslations($achievement, $translateLocales, null);
            // }

            DB::commit();

            $payload = array_merge($achievement->toArray(), [
                'icon' => $this->iconToPresignedUrl($achievement->icon),
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement created.", ['id' => $achievement->id]);

            return ApiResponse::success(
                $payload,
                $this->translationService->getTranslationForApiResponse('achievement_created', 'messages')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ": Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    private function iconToPresignedUrl(?string $icon): ?string
    {
        if (empty($icon)) {
            return null;
        }
        if (str_contains($icon, '://')) {
            return $icon;
        }
        $url = $this->storage->presignedDownloadUrl(
            $icon,
            config('app.aws_temp_url_expires')
        );
        return $url ?: null;
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . "): Entering Achievement update");

        try {
            $achievement = Achievement::findOrFail($id);

            $data = $request->validate([
                'code' => [
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('achievements', 'code')->ignore($achievement->id, 'id'),
                ],
                'name'        => 'required|string|max:255',
                'description' => 'nullable|string',
                'module'      => 'required|string|in:creator,podcast,author,mission,league,level',
                'action_type' => [
                    'required',
                    'string',
                    function ($attribute, $value, $fail) use ($request) {
                        $this->validateModuleActionType($request->module, $value, $fail);
                    },
                ],
                'threshold'   => $this->thresholdRule($request->module, $request->action_type),
                'ref_id'      => $this->refIdRule($request->module),
                'ref_type'    => $this->refTypeRule($request->module),
                'points'      => 'required|integer|min:0',
                'icon'        => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'is_active'   => 'boolean',
                // 'translate_locales'   => 'nullable|array',
                // 'translate_locales.*' => 'string|max:200',
            ]);

            DB::beginTransaction();

            // $originalBaseFields = [
            //     'name'        => $achievement->getOriginal('name') ?? $achievement->name ?? '',
            //     'description' => $achievement->getOriginal('description') ?? $achievement->description ?? '',
            // ];

            $iconKey = $achievement->icon;
            if ($request->hasFile('icon')) {
                if (!empty($achievement->icon)) {
                    $this->storage->delete($achievement->icon);
                }
                $iconKey = $this->storage->putFile('achievements', $request->file('icon'));
            }

            $achievement->update([
                'code'        => $data['code'],
                'name'        => $data['name'],
                'description' => $data['description'] ?? null,
                'module'      => $data['module'],
                'action_type' => $data['action_type'],
                'threshold'   => $data['threshold'] ?? null,
                'ref_id'      => $data['ref_id'] ?? null,
                'ref_type'    => $data['ref_type'] ?? null,
                'points'      => $data['points'],
                'icon'        => $iconKey,
                'is_active'   => $data['is_active'] ?? true,
            ]);

            // $translateLocales = $data['translate_locales'] ?? [];
            // if (!empty($translateLocales)) {
            //     $this->syncAchievementTranslations($achievement, $translateLocales, $originalBaseFields);
            // }

            // $achievement->setAttribute('translated_languages', $achievement->getAvailableTranslationLocales());

            DB::commit();

            $payload = array_merge($achievement->toArray(), [
                'icon' => $this->iconToPresignedUrl($achievement->icon),
            ]);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement updated.", ['id' => $achievement->id]);

            return ApiResponse::success(
                $payload,
                $this->translationService->getTranslationForApiResponse('achievement_updated', 'messages')
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ": Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    // -------------------------------------------------------------------------
    // DESTROY
    // -------------------------------------------------------------------------

    public function destroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting achievement...", ['id' => $id]);

        try {
            $achievement = Achievement::findOrFail($id);

            if (!empty($achievement->icon)) {
                $this->storage->delete($achievement->icon);
            }

            $achievement->forceDelete();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement deleted.", ['id' => $id]);

            return ApiResponse::success(
                null,
                $this->translationService->getTranslationForApiResponse('achievement_deleted', 'messages')
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Achievement not found.", ['id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('achievement_not_found', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to delete achievement.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // TRANSLATIONS
    // -------------------------------------------------------------------------

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . "): Entering updateTranslations for Achievement");

        try {
            DB::beginTransaction();

            $achievement = Achievement::findOrFail($id);
            $locale = App::getLocale();

            $data = $request->validate([
                'name'        => 'sometimes|string|max:255',
                'description' => 'sometimes|string',
            ]);

            $translatableFields = ['name', 'description'];
            $baseFields = array_intersect_key($data, array_flip($translatableFields));

            if (!empty($baseFields)) {
                $translation = $achievement->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            $achievement->load('translations');
            $achievement->applyTranslations();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement translations updated.", [
                'achievement_id' => $achievement->id,
                'locale'         => $locale,
                'fields'         => $baseFields,
            ]);

            return ApiResponse::success(
                $achievement,
                $this->translationService->getTranslationForApiResponse('achievement_translations_updated', 'messages')
            );
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('achievement_not_found', 'messages'),
                404
            );
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . "): Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    public function deleteTranslationsForLocale(Achievement $achievement, string $locale)
    {
        try {
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('invalid_locale', 'messages') ?? 'Invalid locale.',
                    422
                );
            }

            $updated = 0;
            if ($this->moduleTranslationService->removeLocaleForReference(Achievement::class, $achievement->getKey(), $locale)) {
                $updated++;
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                $this->translationService->getTranslationForApiResponse('achievement_translations_locale_removed', 'messages')
                    ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Delete achievement translations for locale error: ' . $e->getMessage(), [
                'achievement_id' => $achievement->getKey(),
                'locale'         => $locale ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    // -------------------------------------------------------------------------
    // PRIVATE HELPERS
    // -------------------------------------------------------------------------

    /**
     * Allowed action_types per module.
     */
    private function allowedActionTypes(): array
    {
        return [
            'creator' => ['post', 'like_given', 'got_like', 'comment_given', 'got_comment', 'follower', 'following', 'award_win'],
            'podcast' => ['post', 'like_given', 'got_like', 'comment_given', 'got_comment'],
            'author'  => ['post', 'view'],
            'mission' => ['mission_complete'],
            'league'  => ['league_reach'],
            'level'   => ['level_reach'],
        ];
    }

    /**
     * Modules that require a ref_id/ref_type instead of a threshold.
     */
    private function refBasedModules(): array
    {
        return ['league', 'level'];
    }

    /**
     * Closure-based validator for module × action_type pairing.
     */
    private function validateModuleActionType(?string $module, string $actionType, callable $fail): void
    {
        $allowed = $this->allowedActionTypes();

        if (!$module || !isset($allowed[$module])) {
            $fail("Invalid or missing module '{$module}'.");
            return;
        }

        if (!in_array($actionType, $allowed[$module], true)) {
            $fail("The action_type '{$actionType}' is not valid for module '{$module}'. Allowed: " . implode(', ', $allowed[$module]));
        }
    }

    /**
     * threshold is required for all non-ref-based modules.
     */
    private function thresholdRule(?string $module, ?string $actionType): string
    {
        if ($module && !in_array($module, $this->refBasedModules(), true)) {
            return 'required|integer|min:1';
        }

        return 'nullable|integer|min:1';
    }

    /**
     * ref_id is required for league/level modules.
     */
    private function refIdRule(?string $module): string
    {
        if ($module && in_array($module, $this->refBasedModules(), true)) {
            return 'required|uuid';
        }

        return 'nullable|uuid';
    }

    /**
     * ref_type is required for league/level modules.
     */
    private function refTypeRule(?string $module): string
    {
        if ($module && in_array($module, $this->refBasedModules(), true)) {
            return 'required|string|in:league,level';
        }

        return 'nullable|string|in:league,level';
    }

    /**
     * Sync translatable fields to target locales.
     */
    private function syncAchievementTranslations(Achievement $achievement, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $baseFields = array_filter([
            'name'        => $achievement->getOriginal('name') ?? $achievement->name ?? '',
            'description' => $achievement->getOriginal('description') ?? $achievement->description ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (!empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $achievement,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => true, 'context' => 'achievement']
            );
        }
    }

    // -------------------------------------------------------------------------
// TOGGLE ACTIVE
// -------------------------------------------------------------------------

    /**
     * Toggle the is_active flag for an achievement.
     * PATCH /admin/achievements/{id}/toggle-active
     */
    public function toggleActive($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Toggling active status for achievement ID: " . $id);

        try {
            $achievement = Achievement::findOrFail($id);

            $achievement->update(['is_active' => !$achievement->is_active]);

            $status = $achievement->is_active ? 'activated' : 'deactivated';

            Log::info(__METHOD__ . "(" . __LINE__ . "): Achievement {$status}.", [
                'id'        => $achievement->id,
                'is_active' => $achievement->is_active,
            ]);

            return ApiResponse::success(
                ['id' => $achievement->id, 'is_active' => $achievement->is_active],
                $this->translationService->getTranslationForApiResponse(
                    $achievement->is_active ? 'achievement_activated' : 'achievement_deactivated',
                    'messages'
                )
            );
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Achievement not found.", ['id' => $id]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('achievement_not_found', 'messages'),
                404
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to toggle achievement status.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
}
