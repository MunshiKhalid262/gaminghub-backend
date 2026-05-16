<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Ad, AdMapping, Blog, ForumTopic};
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\ModuleTranslationService;
use App\Services\ImageService;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\App;

class AdController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected ModuleTranslationService $moduleTranslationService;
    protected ImageService $imageService;

    public function __construct(S3StorageService $storage, TranslationService $translationService, ModuleTranslationService $moduleTranslationService, ImageService $imageService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->moduleTranslationService = $moduleTranslationService;
        $this->imageService = $imageService;
    }

    /* ============================================================
        LIST ADS
    ============================================================ */
    public function index(Request $request)
    {
        try {
            $type     = $request->get('type');
            $position = $request->get('position'); // optional

            if ($type === 'banner') {

                $adsQuery = Ad::banner();

                // Apply position filter ONLY for banner ads
                if ($position) {
                    $adsQuery->where('position', $position);
                }

                $ads = $adsQuery
                    ->latest()
                    ->paginate($request->get('per_page', 10));
            } elseif ($type === 'interstitial') {

                $ads = Ad::interstitial()
                    ->latest()
                    ->paginate($request->get('per_page', 10));
            } else {

                $ads = Ad::latest()
                    ->paginate($request->get('per_page', 10));
            }

            $ads->getCollection()->transform(function ($ad) {
                // Apply translations
                $this->applyAdTranslations($ad);

                $ad->media_url = $this->storage->presignedDownloadUrl(
                    $ad->media_url,
                    config('app.aws_temp_url_expires')
                );

                $ad->ctr = $ad->impressions > 0
                    ? round(($ad->clicks / $ad->impressions) * 100, 2)
                    : 0.00;

                return $ad;
            });

            return ApiResponse::success($ads);
        } catch (\Throwable $e) {

            Log::error('Ads Listing Error', ['error' => $e->getMessage()]);

            return ApiResponse::error('Failed to fetch ads', 500);
        }
    }

    /* ============================================================
        List Super Ads
    ============================================================ */
    public function listSuperAds(Request $request)
    {
        try {

            return $this->superAds($request);

            return ApiResponse::success($ads, 'Super ads retrieved successfully.');
        } catch (\Throwable $e) {

            Log::error('Super Ads Fetch Error', [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Failed to retrieve super ads', 500);
        }
    }

    private function superAds($request)
    {
        $ads = Ad::query()
            ->select([
                'id',
                'title',
                'type',
                'media_url',
                'media_type',
                'redirect_url',
                'super_ad_order',
                'ad_interval'
            ])
            ->where('is_super_ad', true)
            ->where('status', true)
            ->when(
                $request->type,
                fn($q) => $q->where('type', $request->type)
            )
            ->orderBy('super_ad_order')
            ->get();

        $ads->transform(function ($ad) {
            // Apply translations
            $this->applyAdTranslations($ad);

            $ad->media_url = $this->storage->presignedDownloadUrl(
                $ad->media_url,
                config('app.aws_temp_url_expires')
            );
            return $ad;
        });
        return ApiResponse::success($ads, 'Super ads fetched successfully.');
    }

    private function applyAdTranslations($ad)
    {
        $ad->applyAdTranslations();
    }

    /* ============================================================
        CREATE AD
    ============================================================ */
    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $data = $this->validateAd($request);

            // Upload media
            // Upload media
            $folder = $data['type'] === 'banner' ? 'ads/banner' : 'ads/interstitial';
            $file = $data['media'];
            $isImage = str_starts_with($file->getClientMimeType(), 'image/');

            if ($isImage) {
                // Determine config keys based on ad type
                $configKey = $data['type'] === 'banner' ? 'media.ads_banner' : 'media.ads_interstitial';

                $optimizedContent = $this->imageService->optimize(
                    $file,
                    config("{$configKey}.width", 1200),
                    config("{$configKey}.height", 1920),
                    config("{$configKey}.quality", 80)
                );

                $mediaPath = $folder . '/' . Str::uuid() . '.webp';

                $uploadSuccess = $this->storage->put($mediaPath, $optimizedContent, [
                    'ContentType' => 'image/webp'
                ]);

                if (!$uploadSuccess) {
                    throw new \Exception("Failed to upload ad image to S3");
                }
                $mediaType = 'image';
            } else {
                // Video fallback using our streaming putFile method
                $mediaPath = $this->storage->putFile($folder, $file);
                $mediaType = 'video';
            }

            $ad = Ad::create([
                'id'            => (string) Str::uuid(),
                'type'          => $data['type'],
                'title'         => $data['title'],
                'description'   => $data['description'] ?? null,
                'media_url'     => $mediaPath,
                'redirect_url'  => $data['redirect_url'] ?? null,
                'media_type'    => $mediaType,
                'ad_interval'   => $data['ad_interval'],
                'skip_interval' => $data['skip_interval'] ?? null,
                'status'        => true,
                'position'      => $data['type'] === 'banner' ? ($data['position'] ?? null) : null,
                'cta_label'     => $data['cta_label'] ?? null,
            ]);

            $ad->media_url = $this->storage->presignedDownloadUrl(
                $ad->media_url,
                config('app.aws_temp_url_expires')
            );

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncAdTranslations($ad, $translateLocales, null);
            }

            $ad->setAttribute('translated_languages', $ad->getAvailableTranslationLocales());
            DB::commit();

            return ApiResponse::success($ad, 'Ad created successfully');
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Ad Create Error', ['error' => $e->getMessage()]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }

    /* ============================================================
        SHOW AD DETAILS
    ============================================================ */
    public function show(string $id)
    {
        try {
            $ad = Ad::findOrFail($id);
            $ad->applyAdTranslations();
            $ad->setAttribute('translated_languages', $ad->getAvailableTranslationLocales());

            $ad->media_url = $this->storage->presignedDownloadUrl(
                $ad->media_url,
                config('app.aws_temp_url_expires')
            );
            $ad->setAttribute('translated_languages', $ad->getAvailableTranslationLocales());

            return ApiResponse::success($ad);
        } catch (\Throwable $e) {
            Log::error('Ad Fetch Error', ['error' => $e->getMessage()]);
            return ApiResponse::error('Ad not found', 404);
        }
    }

    /* ============================================================
        UPDATE AD
    ============================================================ */
    public function update(Request $request, string $id)
    {
        Log::info(__METHOD__ . ': Ad update started for ID ' . $id);
        DB::beginTransaction();

        try {
            $ad = Ad::findOrFail($id);

            $data = $this->validateAd($request, $ad->id);
            Log::debug(__METHOD__ . ': Validation passed');

            $originalBaseFields = [
                'title' => $ad->getOriginal('title') ?? $ad->title ?? '',
                'description' => $ad->getOriginal('description') ?? $ad->description ?? '',
                'cta_label' => $ad->getOriginal('cta_label') ?? $ad->cta_label ?? '',
            ];

            $updateData = [
                'type'          => $data['type'],
                'title'         => $data['title'],
                'description'   => $data['description'] ?? null,
                'ad_interval'   => $data['ad_interval'],
                'skip_interval' => $data['skip_interval'] ?? null,
                'redirect_url'  => $data['redirect_url'] ?? null,
                'media_url'     => $ad->media_url,
                'media_type'    => $ad->media_type,
                'position'      => $data['type'] === 'banner'
                    ? ($data['position'] ?? null)
                    : null,
                'cta_label'      => $data['cta_label'] ?? null,
            ];

            if ($request->hasFile('media')) {
                $file = $request->file('media');
                $isImage = str_starts_with($file->getClientMimeType(), 'image/');

                $folder = $data['type'] === 'banner' ? 'ads/banner' : 'ads/interstitial';

                Log::debug(__METHOD__ . ': New media detected', ['data' => [
                    'ad_id' => $ad->id,
                    'folder' => $folder,
                    'mime' => $file->getClientMimeType(),
                ]]);

                // Upload new media
                if ($isImage) {
                    $configKey = $data['type'] === 'banner' ? 'media.ads_banner' : 'media.ads_interstitial';

                    $optimizedContent = $this->imageService->optimize(
                        $file,
                        config("{$configKey}.width", 1200),
                        config("{$configKey}.height", 1920),
                        config("{$configKey}.quality", 80)
                    );

                    $newKey = $folder . '/' . Str::uuid() . '.webp';

                    $uploadSuccess = $this->storage->put($newKey, $optimizedContent, [
                        'ContentType' => 'image/webp'
                    ]);

                    if (!$uploadSuccess) {
                        throw new \Exception("Failed to upload ad image to S3");
                    }
                    $newMediaType = 'image';
                } else {
                    // Video
                    $newKey = $this->storage->putFile($folder, $file);
                    $newMediaType = 'video';
                }

                Log::debug(__METHOD__ . ': Media uploaded to S3 key ' . $newKey);

                // Delete old media (best effort)
                if (!empty($ad->media_url)) {
                    try {
                        $this->storage->delete($ad->media_url);
                        Log::debug(__METHOD__ . ': Old media deleted for key ' . $ad->media_url);
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . ': Failed to delete old media', ['data' => [
                            'ad_id' => $ad->id,
                            'old_media_url' => $ad->media_url,
                            'error' => $e->getMessage(),
                        ]]);
                    }
                }

                $updateData['media_url']  = $newKey;
                $updateData['media_type'] = $newMediaType;
            }

            $ad->update($updateData);
            Log::debug(__METHOD__ . ': Ad updated in DB ', ['ad_id' => $ad->id]);

            TranslationHelper::updateLiteralsWithmedia($ad, $updateData);
            Log::debug(__METHOD__ . ': Translations updated');

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncAdTranslations($ad, $translateLocales, $originalBaseFields);
            }

            $ad->setAttribute('translated_languages', $ad->getAvailableTranslationLocales());
            DB::commit();
            Log::info(__METHOD__ . ': Ad update committed');

            $ad->setAttribute('translated_languages', $ad->getAvailableTranslationLocales());

            // Prepare response safely
            $responseAd = $ad->toArray();
            if (!empty($ad->media_url)) {
                $responseAd['media_url'] = $this->storage->presignedDownloadUrl(
                    $ad->media_url,
                    config('app.aws_temp_url_expires')
                );
            }

            return ApiResponse::success($responseAd, 'Ad updated successfully');
        } catch (ValidationException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . ': Validation failed', ['errors' => $e->errors()]);
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ': Ad update failed', [
                'ad_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to update ad', 500);
        }
    }

    /* ============================================================
        DELETE AD
    ============================================================ */
    public function destroy(string $id)
    {
        DB::beginTransaction();

        try {
            $ad = Ad::with(['mappings', 'impressions'])->findOrFail($id);

            // Delete media from S3
            if (!empty($ad->media_url)) {
                $this->storage->delete($ad->media_url);
            }

            // Delete related data
            $ad->mappings()->delete();
            $ad->impressions()->delete();

            $ad->delete();

            DB::commit();

            return ApiResponse::success([], 'Ad deleted successfully');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Ad Delete Error', ['error' => $e->getMessage()]);

            return ApiResponse::error('Failed to delete ad', 500);
        }
    }

    /**
     * Remove all translations for a single locale for the given ad.
     * Does not delete translation row; removes only the given locale from literals.
     */
    public function deleteTranslationsForLocale(string $id, string $locale)
    {
        $ad = Ad::findOrFail($id);
        try {
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('invalid_locale', 'messages') ?? 'Invalid locale.',
                    422
                );
            }

            $updated = 0;
            if ($this->moduleTranslationService->removeLocaleForReference(Ad::class, $ad->getKey(), $locale)) {
                $updated++;
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                $this->translationService->getTranslationForApiResponse('ad_translations_locale_removed', 'messages')
                    ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Delete ad translations for locale error: ' . $e->getMessage(), [
                'ad_id' => $ad->getKey(),
                'locale' => $locale ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Sync ad translatable fields (title, description, cta_label) to target locales via ModuleTranslationService.
     * Matches LAN page: only non-disabled fields are translated (Ads Interval, Ads Type, Ad Redirect url are disabled).
     */
    private function syncAdTranslations(Ad $ad, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $baseFields = array_filter([
            'title' => $ad->getOriginal('title') ?? $ad->title ?? '',
            'description' => $ad->getOriginal('description') ?? $ad->description ?? '',
            'cta_label' => $ad->getOriginal('cta_label') ?? $ad->cta_label ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (!empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $ad,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => true, 'context' => 'ad']
            );
        }
    }

    /* ============================================================
        VALIDATION
    ============================================================ */
    private function validateAd(Request $request, ?string $adId = null): array
    {
        return $request->validate([
            'type' => 'required|in:banner,interstitial',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',

            'media' => [
                $adId ? 'nullable' : 'required',
                'file',
                'mimes:jpg,jpeg,png,webp,mp4',
            ],

            'ad_interval' => 'required|integer|min:5',

            'skip_interval' => 'nullable|required_if:type,interstitial|integer|min:5',
            'redirect_url' => 'nullable|url',
            'position' => [
                'nullable',
                'in:top,middle,bottom,side',
                function ($attr, $value, $fail) use ($request) {
                    if ($request->type !== 'banner') {
                        $fail('Position is only allowed for banner ads.');
                    }
                }
            ],
            'cta_label' => 'sometimes|string|max:255',
            'translate_locales' => 'nullable|array',
            'translate_locales.*' => 'string|max:20',
        ]);
    }

    /* ============================================================
        Sync Banner Ads to Blogs
    ============================================================ */
    public function syncBannerAds(Request $request, string $blogId)
    {
        return $this->syncAdsInternal(
            request: $request,
            blogId: $blogId,
            adType: 'banner',
            rules: [
                'add' => 'nullable|array',
                'update' => 'nullable|array',
                'remove' => 'nullable|array',

                'add.*.ad_id' => 'required|uuid|exists:ads,id',
                'add.*.sequence' => 'required|integer|min:1',
                'add.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'add.*.is_active' => 'nullable|boolean',

                'update.*.ad_id' => 'required|uuid|exists:ads,id',
                'update.*.sequence' => 'required|integer|min:1',
                'update.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'update.*.is_active' => 'nullable|boolean',

                'remove.*.ad_id' => 'required|uuid|exists:ads,id',
            ],
            extraFields: []
        );
    }


    /* ============================================================
        Sync Interstitial Ads to Blogs
    ============================================================ */
    public function syncInterstitialAds(Request $request, string $blogId)
    {
        return $this->syncAdsInternal(
            request: $request,
            blogId: $blogId,
            adType: 'interstitial',
            rules: [
                'add' => 'nullable|array',
                'update' => 'nullable|array',
                'remove' => 'nullable|array',

                'add.*.ad_id' => 'required|uuid|exists:ads,id',
                'add.*.sequence' => 'required|integer|min:1',
                'add.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'add.*.custom_skip_interval' => 'nullable|integer|min:1|max:300',
                'add.*.skip_behavior' => 'nullable|in:immediate_next,deferred_next',
                'add.*.is_active' => 'nullable|boolean',

                'update.*.ad_id' => 'required|uuid|exists:ads,id',
                'update.*.sequence' => 'required|integer|min:1',
                'update.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'update.*.custom_skip_interval' => 'nullable|integer|min:1|max:300',
                'update.*.skip_behavior' => 'nullable|in:immediate_next,deferred_next',
                'update.*.is_active' => 'nullable|boolean',

                'remove.*.ad_id' => 'required|uuid|exists:ads,id',
            ],
            extraFields: ['custom_skip_interval', 'skip_behavior']
        );
    }

    private function syncAdsInternal(
        Request $request,
        string $blogId,
        string $adType,
        array $rules,
        array $extraFields = []
    ) {
        DB::beginTransaction();

        try {
            Blog::where('id', $blogId)->firstOrFail();

            $data = $request->validate($rules);

            $add    = collect($data['add'] ?? []);
            $update = collect($data['update'] ?? []);
            $remove = collect($data['remove'] ?? []);

            // 🔐 Validate ad type
            $allAdIds = $add->pluck('ad_id')
                ->merge($update->pluck('ad_id'))
                ->merge($remove->pluck('ad_id'))
                ->unique()
                ->values();

            $validAdIds = Ad::whereIn('id', $allAdIds)
                ->where('type', $adType)
                ->pluck('id');

            if ($validAdIds->count() !== $allAdIds->count()) {
                return ApiResponse::error("Invalid {$adType} ad detected", 422);
            }

            // ➖ Soft remove ads
            if ($remove->isNotEmpty()) {
                AdMapping::where([
                    'mappable_id' => $blogId,
                    'mappable_type' => Blog::class,
                ])
                    ->whereIn('ad_id', $remove->pluck('ad_id'))
                    ->update([
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
            }

            // 🔁 Update existing mappings
            foreach ($update as $item) {
                $payload = [
                    'sequence' => $item['sequence'],
                    'custom_ad_interval' => $item['custom_ad_interval'] ?? null,
                    'is_active' => $item['is_active'] ?? true,
                    'updated_at' => now(),
                ];

                foreach ($extraFields as $field) {
                    if (array_key_exists($field, $item)) {
                        $payload[$field] = $item[$field];
                    }
                }

                AdMapping::where([
                    'mappable_id' => $blogId,
                    'mappable_type' => Blog::class,
                    'ad_id' => $item['ad_id'],
                ])->update($payload);
            }

            // ➕ Add new mappings
            if ($add->isNotEmpty()) {
                $now = now();

                foreach ($add as $item) {
                    $payload = [
                        'sequence' => $item['sequence'],
                        'custom_ad_interval' => $item['custom_ad_interval'] ?? null,
                        'is_active' => true,
                        'updated_at' => $now,
                    ];

                    foreach ($extraFields as $field) {
                        $payload[$field] = $item[$field] ?? null;
                    }

                    $updated = AdMapping::where([
                        'mappable_id' => $blogId,
                        'mappable_type' => Blog::class,
                        'ad_id' => $item['ad_id'],
                        'is_active' => false,
                    ])->update($payload);

                    // If no inactive mapping existed → insert new
                    if ($updated === 0) {
                        AdMapping::insert(array_merge($payload, [
                            'id' => (string) Str::uuid(),
                            'ad_id' => $item['ad_id'],
                            'mappable_id' => $blogId,
                            'mappable_type' => Blog::class,
                            'created_at' => $now,
                        ]));
                    }
                }
            }

            DB::commit();

            return ApiResponse::success([], ucfirst($adType) . ' ads synced successfully');
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Sync Ads Error', [
                'blog_id' => $blogId,
                'ad_type' => $adType,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error("Failed to sync {$adType} ads", 500);
        }
    }



    /* ============================================================
        List Ads for Selection by Type
    ============================================================ */
    public function getAdsForBlogByType(string $blogId, string $adType)
    {
        try {
            Blog::where('id', $blogId)->firstOrFail();

            if (!in_array($adType, ['banner', 'interstitial'])) {
                return ApiResponse::error('Invalid ad type', 422);
            }

            $mappings = AdMapping::with('ad.translations')
                ->where('mappable_id', $blogId)
                ->where('mappable_type', Blog::class)
                ->where('is_active', true)
                ->whereHas('ad', fn($q) => $q->where('type', $adType))
                ->orderBy('sequence')
                ->get()
                ->map(function ($mapping) use ($adType) {

                    $ad = $mapping->ad;
                    $ad->applyAdTranslations();

                    return [
                        'ad_id' => $ad->id,
                        'title' => $ad->title,
                        'description' => $ad->description,
                        'media_type' => $ad->media_type,
                        'media_url' => $ad->media_url
                            ? $this->storage->presignedDownloadUrl(
                                $ad->media_url,
                                config('app.aws_temp_url_expires')
                            )
                            : null,

                        // ✅ POSITION COMES FROM ADS TABLE
                        'position' => $ad->position ?? 'top',

                        'sequence' => $mapping->sequence,
                        'is_active' => (bool) $mapping->is_active,
                        'custom_ad_interval' => $mapping->custom_ad_interval,
                        'custom_skip_interval' => $adType === 'interstitial'
                            ? $mapping->custom_skip_interval
                            : null,
                        'skip_behavior' => $adType === 'interstitial'
                            ? $mapping->skip_behavior
                            : null,
                        'clicks' => $ad->clicks,
                        'impressions' => $ad->impressions,
                        'ctr' => $ad->impressions > 0
                            ? round(($ad->clicks / $ad->impressions) * 100, 2)
                            : 0.00,
                    ];
                });

            /* ================================
           GROUP ONLY FOR BANNER ADS
        ================================= */
            if ($adType === 'banner') {
                $grouped = [
                    'top' => [],
                    'middle' => [],
                    'bottom' => [],
                    'side' => [],
                ];

                foreach ($mappings as $ad) {
                    $position = $ad['position'];

                    // safety fallback
                    if (!isset($grouped[$position])) {
                        $position = 'top';
                    }

                    $grouped[$position][] = collect($ad)->except('position');
                }

                return ApiResponse::success([
                    'blog_id' => $blogId,
                    'ad_type' => $adType,
                    'ads' => $grouped,
                ]);
            }

            // 🔁 Interstitial remains unchanged
            return ApiResponse::success([
                'blog_id' => $blogId,
                'ad_type' => $adType,
                'ads' => $mappings->values(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Fetch Blog Ad Mappings Error', [
                'blog_id' => $blogId,
                'ad_type' => $adType,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to fetch ad mappings', 500);
        }
    }

    /* ============================================================
        Update Translations for an Ad
    ============================================================ */
    public function updateTranslations(Request $request, string $id)
    {
        DB::beginTransaction();

        try {
            $lang = App::getLocale();

            $data = $request->validate([
                'title'       => 'sometimes|string|max:255',
                'description' => 'sometimes|string|max:1000',
                'media'       => 'sometimes|file|mimes:jpg,jpeg,png,webp,mp4',
                'cta_label'   => 'sometimes|string|max:255',
            ]);

            if (empty($data)) {
                return ApiResponse::error('Nothing to update', 422);
            }

            $ad = Ad::findOrFail($id);

            /*
        |--------------------------------------------------------------------------
        | Upload Media (If Provided)
        |--------------------------------------------------------------------------
        */
            if ($request->hasFile('media')) {

                $folder = $ad->type === 'banner'
                    ? "ads/banner/{$lang}"
                    : "ads/interstitial/{$lang}";

                $mediaPath = $this->storage->putFile($folder, $request->file('media'));

                $data['media_url'] = $mediaPath;
            }

            /*
        |--------------------------------------------------------------------------
        | Update Translation Literals
        |--------------------------------------------------------------------------
        */
            $translation = $ad->translations()->firstOrCreate([], ['literals' => []]);

            $literals = $translation->literals ?? [];

            $literals[$lang] = array_merge(
                $literals[$lang] ?? [],
                collect($data)->only(['title', 'description', 'media_url', 'cta_label'])->toArray()
            );

            $translation->update(['literals' => $literals]);

            Log::debug('[AdTranslation][UPDATE]', ['extra' => [
                'ad_id' => $ad->id,
                'lang' => $lang,
                'literals' => $literals[$lang],
            ]]);

            DB::commit();

            /*
        |--------------------------------------------------------------------------
        | Prepare API Response
        |--------------------------------------------------------------------------
        */
            $ad->load('translations');
            $ad = TranslationHelper::applyToModels($ad);

            try {
                $ad->media_url = $this->storage->presignedDownloadUrl(
                    $ad->media_url,
                    config('app.aws_temp_url_expires')
                );
            } catch (\Throwable $e) {
                $ad->media_url = null;
            }

            return ApiResponse::success(
                $ad,
                $this->translationService->getTranslationForApiResponse(
                    'ad_translation_updated',
                    'messages'
                )
            );
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Ad translation update failed', ['extra' => [
                'ad_id' => $id,
                'error' => $e->getMessage(),
            ]]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse(
                    'something_went_wrong',
                    'messages'
                ),
                500
            );
        }
    }

    /* ============================================================
        Sync Banner Ads to Forum Topic
    ============================================================ */
    public function syncBannerAdsForTopic(Request $request, string $topicId)
    {
        return $this->syncAdsInternalForTopic(
            request: $request,
            topicId: $topicId,
            adType: 'banner',
            rules: [
                'add'    => 'nullable|array',
                'update' => 'nullable|array',
                'remove' => 'nullable|array',

                'add.*.ad_id' => 'required|uuid|exists:ads,id',
                'add.*.sequence' => 'required|integer|min:1',
                'add.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'add.*.is_active' => 'nullable|boolean',

                'update.*.ad_id' => 'required|uuid|exists:ads,id',
                'update.*.sequence' => 'required|integer|min:1',
                'update.*.custom_ad_interval' => 'nullable|integer|min:5|max:3600',
                'update.*.is_active' => 'nullable|boolean',

                'remove.*.ad_id' => 'required|uuid|exists:ads,id',
            ]
        );
    }

    /* ============================================================
        Internal Sync Handler
    ============================================================ */
    private function syncAdsInternalForTopic(
        Request $request,
        string $topicId,
        string $adType,
        array $rules
    ) {
        Log::info('Forum topic ad sync started', [
            'topic_id' => $topicId,
            'ad_type'  => $adType,
        ]);

        DB::beginTransaction();

        try {
            // Ensure topic exists
            ForumTopic::where('id', $topicId)->firstOrFail();

            $data = $request->validate($rules);

            $add    = collect($data['add'] ?? []);
            $update = collect($data['update'] ?? []);
            $remove = collect($data['remove'] ?? []);

            // Validate banner ads only
            $allAdIds = $add->pluck('ad_id')
                ->merge($update->pluck('ad_id'))
                ->merge($remove->pluck('ad_id'))
                ->unique()
                ->values();

            $validAdIds = Ad::whereIn('id', $allAdIds)
                ->where('type', $adType)
                ->pluck('id');

            if ($validAdIds->count() !== $allAdIds->count()) {
                return ApiResponse::error('Invalid banner ad detected', 422);
            }

            // Soft remove mappings
            if ($remove->isNotEmpty()) {
                AdMapping::where([
                    'mappable_id'   => $topicId,
                    'mappable_type' => ForumTopic::class,
                ])
                    ->whereIn('ad_id', $remove->pluck('ad_id'))
                    ->update([
                        'is_active'  => false,
                        'updated_at' => now(),
                    ]);
            }

            // Update existing mappings
            foreach ($update as $item) {
                AdMapping::where([
                    'mappable_id'   => $topicId,
                    'mappable_type' => ForumTopic::class,
                    'ad_id'         => $item['ad_id'],
                ])->update([
                    'sequence'           => $item['sequence'],
                    'custom_ad_interval' => $item['custom_ad_interval'] ?? null,
                    'is_active'          => $item['is_active'] ?? true,
                    'updated_at'         => now(),
                ]);
            }

            // Add new mappings
            if ($add->isNotEmpty()) {
                $now = now();

                foreach ($add as $item) {
                    $payload = [
                        'sequence'           => $item['sequence'],
                        'custom_ad_interval' => $item['custom_ad_interval'] ?? null,
                        'is_active'          => true,
                        'updated_at'         => $now,
                    ];

                    // Reactivate if mapping exists but inactive
                    $updated = AdMapping::where([
                        'mappable_id'   => $topicId,
                        'mappable_type' => ForumTopic::class,
                        'ad_id'         => $item['ad_id'],
                        'is_active'     => false,
                    ])->update($payload);

                    // Otherwise insert new mapping
                    if ($updated === 0) {
                        AdMapping::insert(array_merge($payload, [
                            'id'             => (string) Str::uuid(),
                            'ad_id'          => $item['ad_id'],
                            'mappable_id'    => $topicId,
                            'mappable_type'  => ForumTopic::class,
                            'created_at'     => $now,
                        ]));
                    }
                }
            }

            DB::commit();

            Log::info('Forum topic banner ads synced successfully', [
                'topic_id' => $topicId,
            ]);

            return ApiResponse::success([], 'Banner ads synced successfully');
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Forum topic ad sync failed', [
                'topic_id' => $topicId,
                'error'    => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to sync banner ads', 500);
        }
    }

    /* ============================================================
    List Banner Ads for Forum Topic
============================================================ */
    public function getBannerAdsByTopic(string $topicId)
    {
        try {
            // Ensure topic exists
            ForumTopic::where('id', $topicId)->firstOrFail();

            $mappings = AdMapping::with('ad.translations')
                ->where('mappable_id', $topicId)
                ->where('mappable_type', ForumTopic::class)
                ->where('is_active', true)
                ->whereHas('ad', fn($q) => $q->where('type', 'banner'))
                ->orderBy('sequence')
                ->get()
                ->map(function ($mapping) {

                    $ad = $mapping->ad;
                    $ad->applyAdTranslations();

                    return [
                        'ad_id' => $ad->id,
                        'title' => $ad->title,
                        'description' => $ad->description,
                        'media_type' => $ad->media_type,
                        'media_url' => $ad->media_url
                            ? $this->storage->presignedDownloadUrl(
                                $ad->media_url,
                                config('app.aws_temp_url_expires')
                            )
                            : null,

                        // POSITION COMES FROM ADS TABLE
                        'position' => $ad->position ?? 'top',

                        'sequence' => $mapping->sequence,
                        'is_active' => (bool) $mapping->is_active,
                        'custom_ad_interval' => $mapping->custom_ad_interval,
                        'clicks' => $ad->clicks,
                        'impressions' => $ad->impressions,
                        'ctr' => $ad->impressions > 0
                            ? round(($ad->clicks / $ad->impressions) * 100, 2)
                            : 0.00,
                    ];
                });

            /* ================================
            GROUP BY POSITION (BANNER ONLY)
        ================================= */
            $grouped = [
                'top' => [],
                'middle' => [],
                'bottom' => [],
                'side' => [],
            ];

            foreach ($mappings as $ad) {
                $position = $ad['position'];

                // safety fallback
                if (!isset($grouped[$position])) {
                    $position = 'top';
                }

                $grouped[$position][] = collect($ad)->except('position');
            }

            return ApiResponse::success([
                'topic_id' => $topicId,
                'ad_type'  => 'banner',
                'ads'      => $grouped,
            ]);
        } catch (\Throwable $e) {
            Log::error('Fetch Forum Topic Banner Ads Error', [
                'topic_id' => $topicId,
                'error'    => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to fetch banner ads', 500);
        }
    }

    /* ============================================================
        Toggle Super Ad Status
    ============================================================ */
    public function toggleSuperAd(string $id)
    {
        try {
            $ad = Ad::findOrFail($id);

            $ad->is_super_ad = !$ad->is_super_ad;

            if (!$ad->is_super_ad) {
                $ad->super_ad_order = null;
            } else {
                if (!$ad->super_ad_order) {

                    $maxOrder = Ad::where('is_super_ad', true)->max('super_ad_order');

                    $ad->super_ad_order = $maxOrder ? $maxOrder + 1 : 1;
                }
            }

            $ad->save();

            return ApiResponse::success(
                ['is_super_ad' => $ad->is_super_ad],
                $this->translationService->getTranslationForApiResponse(
                    'super_ad_status_updated',
                    'messages'
                ) ?? 'Super ad status updated successfully.'
            );
        } catch (\Throwable $e) {

            Log::error('Toggle Super Ad Error', [
                'ad_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to toggle super ad status', 500);
        }
    }

    /* ============================================================
        Update Order of Super Ads
    ============================================================ */
    public function updateOrderOfSuperAds(Request $request)
    {
        try {

            $data = $request->validate([
                'ads' => 'required|array',
                'ads.*.id' => 'required|uuid|exists:ads,id',
                'ads.*.order' => 'required|integer|min:1',
            ]);

            DB::transaction(function () use ($data) {

                foreach ($data['ads'] as $item) {

                    Ad::where('id', $item['id'])
                        ->where('is_super_ad', true)
                        ->update([
                            'super_ad_order' => $item['order']
                        ]);
                }
            });

            $ads = $this->superAds($request);

            return ApiResponse::success([$ads], 'Super ad order updated successfully.');
        } catch (ValidationException $e) {

            return ApiResponse::error($e->errors(), 422);
        } catch (\Throwable $e) {

            Log::error('Update Super Ad Order Error', [
                'error' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to update super ad order', 500);
        }
    }
}
