<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Models\League;
use App\Models\LeagueRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;
use App\Services\ModuleTranslationService;

class LeagueController extends Controller
{
    protected S3StorageService $storage;

    protected ModuleTranslationService $moduleTranslationService;

    public function __construct(S3StorageService $storage, ModuleTranslationService $moduleTranslationService)
    {
        $this->storage = $storage;
        $this->moduleTranslationService = $moduleTranslationService;
    }
    /**
     * List all leagues with rules
     */
    public function index()
    {
        Log::info('Fetching all leagues with rules');

        $leagues = League::with('rule')
            ->orderBy('level')
            ->get()
            ->map(function ($league) {
                return $this->formatLeagueResponse($league);
            });

        return ApiResponse::success($leagues);
    }

    private function formatLeagueResponse(League $league): League
    {
        $league->setAttribute(
            'icon_url',
            $league->icon
                ? $this->storage->presignedDownloadUrl(
                    $league->icon,
                    config('app.aws_temp_url_expires')
                )
                : null
        );

        return $league;
    }

    /**
     * Get league details for edit
     */
    public function show(string $leagueId)
    {
        Log::info('Fetching league details for edit');

        try {
            $league = League::with('rule')->findOrFail($leagueId);
            $league->applyTranslations();
            $league->setAttribute('translated_languages', $league->getAvailableTranslationLocales());

            $league = $this->formatLeagueResponse($league);

            Log::info('League details fetched successfully');

            return ApiResponse::success($league);
        } catch (\Exception $e) {
            Log::error('Error occurred while fetching league details');
            return ApiResponse::error('League not found', 404);
        }
    }

    /**
     * Create a new league with rules
     */
    public function store(Request $request)
    {
        Log::info('Creating new league started');

        try {
            DB::beginTransaction();

            $data = $request->validate([
                'name' => 'required|string|max:100',
                'level' => 'required|integer|min:1|unique:leagues,level',
                'is_active' => 'nullable|boolean',
                'rules.promote_count' => 'required|integer|min:0',
                'rules.demote_count' => 'required|integer|min:0',
                'rules.group_size' => 'required|integer|min:1',
                'rules.min_weekly_points' => 'nullable|integer|min:0',
                'icon' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
                'icon_gradient_one' => [
                    'nullable',
                    'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'
                ],
                'icon_gradient_two' => [
                    'nullable',
                    'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'
                ],
            ]);

            $key = null;
            if ($request->hasFile('icon')) {
                $key = $this->storage->putFile('leagues/icons', $request->file('icon'));
            }

            $league = League::create([
                'name' => $data['name'],
                'level' => $data['level'],
                'is_active' => $data['is_active'] ?? true,
                'icon' => $key,
            ]);

            LeagueRule::create([
                'league_id' => $league->id,
                'promote_count' => $data['rules']['promote_count'],
                'demote_count' => $data['rules']['demote_count'],
                'group_size' => $data['rules']['group_size'],
                'min_weekly_points' => $data['rules']['min_weekly_points'] ?? 0,
                'icon_gradient_one' => $data['icon_gradient_one'] ?? null,
                'icon_gradient_two' => $data['icon_gradient_two'] ?? null,
            ]);

            $translateLocales = $data['translate_locales'] ?? [];
            if (! empty($translateLocales)) {
                $this->syncLeagueTranslations($league, $translateLocales, null);
            }

            DB::commit();

            $league->load('rule');
            $league->setAttribute('translated_languages', $league->getAvailableTranslationLocales());

            $payload = $league->toArray();
            $payload['icon_url'] = $league->icon
                ? $this->storage->presignedDownloadUrl($league->icon, config('app.aws_temp_url_expires'))
                : null;

            Log::info('New league created successfully');

            return ApiResponse::success(
                $payload,
                'League created successfully'
            );
        } catch (ValidationException $e) {
            Log::warning('League creation failed due to validation error');
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Unexpected error occurred while creating league');
            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Update league & rules
     */
    public function update(Request $request, string $leagueId)
    {
        Log::info('Updating league started');

        try {
            DB::beginTransaction();

            $league = League::with('rule')->findOrFail($leagueId);

            $data = $request->validate([
                'name' => 'required|string|max:100',
                'level' => 'required|integer|min:1|unique:leagues,level,' . $league->id,
                'is_active' => 'nullable|boolean',
                'icon' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
                'rules.promote_count' => 'required|integer|min:0',
                'rules.demote_count' => 'required|integer|min:0',
                'rules.group_size' => 'required|integer|min:1',
                'rules.min_weekly_points' => 'nullable|integer|min:0',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|in:zh,cn,de,fr,es,en,it,ro',
                'icon_gradient_one' => [
                    'nullable',
                    'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'
                ],
                'icon_gradient_two' => [
                    'nullable',
                    'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'
                ],
            ]);

            $originalName = $league->getRawOriginal('name');

            // ✅ If new icon uploaded
            if ($request->hasFile('icon')) {
                if ($league->icon) {
                    $this->storage->delete($league->icon);
                }
                $key = $this->storage->putFile('leagues/icons', $request->file('icon'));
                $league->icon = $key;
            }

            $league->name = $data['name'];
            $league->level = $data['level'];
            $league->is_active = $data['is_active'] ?? $league->is_active;
            $league->icon_gradient_one = $data['icon_gradient_one'] ?? $league->icon_gradient_one;
            $league->icon_gradient_two = $data['icon_gradient_two'] ?? $league->icon_gradient_two;
            $league->save();

            $league->rule()->update([
                'promote_count' => $data['rules']['promote_count'],
                'demote_count' => $data['rules']['demote_count'],
                'group_size' => $data['rules']['group_size'],
                'min_weekly_points' => $data['rules']['min_weekly_points'] ?? 0,
            ]);

            $translateLocales = $data['translate_locales'] ?? [];
            if (! empty($translateLocales)) {
                $this->syncLeagueTranslations($league, $translateLocales, ['name' => $originalName]);
            }

            DB::commit();

            $league->load('rule');
            $league->setAttribute('translated_languages', $league->getAvailableTranslationLocales());

            $payload = $league->toArray();
            $payload['icon_url'] = $league->icon
                ? $this->storage->presignedDownloadUrl($league->icon, config('app.aws_temp_url_expires'))
                : null;

            Log::info('League updated successfully');

            return ApiResponse::success(
                $payload,
                'League updated successfully'
            );
        } catch (ValidationException $e) {
            Log::warning('League update failed due to validation error');
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Unexpected error occurred while updating league: ' . $e->getMessage());
            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Toggle league active / inactive
     */
    public function toggleStatus(string $leagueId)
    {
        Log::info('Toggling league active status');

        try {
            $league = League::findOrFail($leagueId);
            $league->is_active = ! $league->is_active;
            $league->save();

            Log::info('League status toggled successfully');

            return ApiResponse::success(
                $league,
                'League status updated successfully'
            );
        } catch (\Exception $e) {
            Log::error('Error occurred while toggling league status');
            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Delete league and all related data
     */
    public function destroy(string $leagueId)
    {
        Log::info('Deleting league started');

        try {
            DB::beginTransaction();

            $league = League::findOrFail($leagueId);
            $league->delete();

            DB::commit();

            Log::info('League and related data deleted successfully');

            return ApiResponse::success(null, 'League deleted successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Unexpected error occurred while deleting league');
            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Remove all translations for a single locale for the given league (name only).
     */
    public function deleteTranslationsForLocale(string $id, string $locale): \Illuminate\Http\JsonResponse
    {
        try {
            $league = League::findOrFail($id);
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error('Invalid locale.', 422);
            }

            $updated = 0;
            if ($this->moduleTranslationService->removeLocaleForReference(League::class, $league->getKey(), $locale)) {
                $updated++;
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error('Delete league translations for locale: ' . $e->getMessage(), [
                'league_id' => $id ?? null,
                'locale' => $locale ?? null,
            ]);

            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Manual update of league translations (name only) for the current request locale.
     */
    public function updateTranslations(Request $request, string $id): \Illuminate\Http\JsonResponse
    {
        try {
            $lang = App::getLocale();
            $data = $request->validate([
                'name' => 'required|string|max:255',
            ]);

            $league = League::findOrFail($id);
            $translation = $league->translations()->firstOrCreate([], ['literals' => []]);
            $literals = $translation->literals ?? [];
            $literals[$lang] = array_merge($literals[$lang] ?? [], $data);
            $translation->update(['literals' => $literals]);

            Log::debug('[LeagueTranslation] Manual update', ['id' => $league->id, 'language' => $lang]);

            return ApiResponse::success($league->fresh(), 'League translation updated.');
        } catch (ValidationException $e) {
            return ApiResponse::error($e->errors(), 422);
        } catch (\Exception $e) {
            Log::error('League updateTranslations: ' . $e->getMessage());

            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Auto-translation: sync league name to selected locales (same pattern as Game).
     *
     * @param  array<string>  $targetLocales  From request translate_locales; 'en' is auto-included.
     * @param  array{name?: string}|null  $originalBaseFields  For update; null = create.
     */
    private function syncLeagueTranslations(League $league, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $baseFields = array_filter([
            'name' => $league->getOriginal('name') ?? $league->name ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (! empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $league,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => false, 'context' => 'league']
            );
        }
    }
}
