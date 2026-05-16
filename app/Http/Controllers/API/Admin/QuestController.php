<?php

namespace App\Http\Controllers\API\Admin;

use App\Events\NotifyQuestApproved;
use App\Events\NotifyQuestRejected;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{Quest, QuestSubtask, QuestCompletion, RewardPointsHistory};
use App\Helpers\ApiResponse;
use App\Helpers\TranslationHelper;
use Illuminate\Support\Facades\{DB, App};
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\ModuleTranslationService;
use Illuminate\Support\Facades\Log;

class QuestController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected ModuleTranslationService $moduleTranslationService;

    public function __construct(S3StorageService $storage, TranslationService $translationService, ModuleTranslationService $moduleTranslationService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->moduleTranslationService = $moduleTranslationService;
    }
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching quest list...");

        try {
            // Validate query params
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'status' => 'sometimes|in:active,inactive',
                'category' => 'sometimes|string|max:255',
            ]);

            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful for quest list request.");

            $query = Quest::query();

            // Apply search on title or description
            if ($request->filled('search')) {
                $search = $request->get('search');
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'LIKE', "%{$search}%")
                        ->orWhere('description', 'LIKE', "%{$search}%");
                });
            }

            // Filter by status or category
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('category')) {
                $query->where('category', $request->category);
            }

            // Paginate results
            $perPage = $request->get('per_page', 10);
            $quests = $query->orderByDesc('created_at')->paginate($perPage);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Quest list fetched successfully.", [
                'count' => $quests->total()
            ]);

            return ApiResponse::success($quests, $this->translationService->getTranslationForApiResponse('quest_list_fetched', 'messages'));
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for quest list.", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch quest list.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * Get quest details
     */
    public function show($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching quest details for ID: " . $id);

        try {
            $quest = Quest::with('subtasks') // eager load subtasks if any
                ->findOrFail($id);
            $quest->applyTranslations();
            $quest->setAttribute('translated_languages', $quest->getAvailableTranslationLocales());

            Log::info(__METHOD__ . "(" . __LINE__ . "): Quest details fetched successfully.", ['quest_id' => $id]);
            return ApiResponse::success($quest, $this->translationService->getTranslationForApiResponse('quest_details_fetched', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Quest not found.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('quest_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch quest details.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    /**
     * Create new quest
     */
    public function store(Request $request)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering Quest store");

        try {
            if ($request->has('config') && is_string($request->config)) {
                $decoded = json_decode($request->config, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $request->merge(['config' => $decoded]);
                }
            }
            $data = $request->validate([
                'title' => 'required|string|max:255|unique:quests,title',
                'description' => 'nullable|string',
                'type' => 'required|in:simple,subtask',
                'points' => 'nullable|integer|min:0',
                'button_text' => 'nullable|string|max:100',
                'platform' => 'nullable|string|max:100',
                'action_type' => 'nullable|string|max:100|in:oauth,wallet_connect,api_check, manual_proof,api_action,daily_login',
                'category' => 'required|string|max:100|in:Social Media,Engagement,Daily Challenge,Community,Gameplay',
                'config' => 'required|array',
                'config.type' => 'required|string|in:link_account,share_post,hashtag_post,event_participation,follow_account,like_post,subscribe_channel,login_streak,followers_count,first_post,first_comment,first_stream,following_count,post_count,game_review',
                'config.min_followers' => 'nullable|integer|min:1',
                'config.min_following' => 'nullable|integer|min:1',
                'config.min_rating' => 'nullable|integer|min:1|max:5',
                'config.target_count' => 'nullable|integer|min:1',
                'config.url' => 'nullable|url',
                'config.hashtag' => 'nullable|string|max:100',
                'is_active' => 'boolean',
                'start_date' => 'required_if:is_permanent,false|date',
                'end_date' => 'required_if:is_permanent,false|date|after_or_equal:start_date',
                // 'auto_approval' => 'boolean',
                'is_permanent' => 'boolean',
                'streak_enabled' => 'boolean',
                'required_days' => 'nullable|integer',
                'bonus_points' => 'nullable|integer',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|max:200',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048', // max 2MB
                'module' => 'nullable|string|in:' . implode(',', array_keys(config('quest_modules'))),
            ]);

            // Validate config dynamically
            $this->validateConfig($data['config']);

            if ($data['config']['type'] === 'game_review') {

                $minRating = $data['config']['min_rating'] ?? null;

                if ($minRating < 1 || $minRating > 5) {
                    throw ValidationException::withMessages([
                        'config.min_rating' => 'Rating must be between 1 and 5'
                    ]);
                }

                if (isset($data['config']['target_count']) && $data['config']['target_count'] < 1) {
                    throw ValidationException::withMessages([
                        'config.target_count' => 'Target count must be greater than 0'
                    ]);
                }
            }

            DB::beginTransaction();

            $imageKey = null;

            if ($request->hasFile('image')) {
                $imageKey = $this->storage->putFile('quests', $request->file('image'));
            }

            $quest = Quest::create([
                'title' => $data['title'],
                'slug' => Str::slug($data['title']),
                'description' => $data['description'] ?? null,
                'image' => $imageKey,
                'type' => $data['type'],
                'points' => $data['type'] === 'simple' ? ($data['points'] ?? 0) : 0,
                'button_text' => $data['button_text'] ?? null,
                'platform' => $data['platform'] ?? null,
                'action_type' => $data['action_type'] ?? null,
                'category' => $data['category'],
                'config' => $data['config'] ?? null,
                'is_permanent' => $data['is_permanent'] ?? false,
                'start_date' => $data['is_permanent'] ?? false ? null : ($data['start_date'] ?? null),
                'end_date' => $data['is_permanent'] ?? false ? null : ($data['end_date'] ?? null),
                'auto_approval' => false,
                'is_active' => $data['is_active'] ?? true,
                'streak_enabled' => $data['streak_enabled'] ?? false,
                'required_days' => $data['required_days'] ?? null,
                'bonus_points' => $data['bonus_points'] ?? null,
                'module' => $data['module'] ?? null,
            ]);

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncQuestTranslations($quest, $translateLocales, null);
            }

            DB::commit();
            return ApiResponse::success($quest->load('subtasks'), $this->translationService->getTranslationForApiResponse('quest_created', 'messages'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ": Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Update Quest
     */
    public function update(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering Quest update");

        try {
            $quest = Quest::with('subtasks')->findOrFail($id);

            if ($request->has('config') && is_string($request->config)) {
                $decoded = json_decode($request->config, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $request->merge(['config' => $decoded]);
                }
            }

            $data = $request->validate([
                'title' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('quests', 'title')->ignore($quest->id, 'id'),
                ],
                'description' => 'nullable|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048', // max 2MB
                'type' => 'required|in:simple,subtask',
                'points' => 'nullable|integer|min:0',
                'button_text' => 'nullable|string|max:100',
                'platform' => 'nullable|string|max:100',
                'action_type' => 'nullable|string|max:100',
                'category' => 'required|string|max:100|in:Social Media,Engagement,Daily Challenge,Community,Gameplay',
                'config' => 'required|array',
                'config.type' => 'required|string|in:link_account,share_post,hashtag_post,event_participation,follow_account,like_post,subscribe_channel,multi_platform,login_streak,followers_count,first_post,first_comment,first_stream,following_count,post_count,game_review',
                'config.url' => 'nullable|url',
                'config.min_followers' => 'nullable|integer|min:1',
                'config.min_following' => 'nullable|integer|min:1',
                'config.hashtag' => 'nullable|string|max:100',
                'config.min_rating' => 'nullable|integer|min:1|max:5',
                'config.target_count' => 'nullable|integer|min:1',
                'is_active' => 'boolean',
                'is_permanent' => 'boolean',
                'start_date' => 'required_if:is_permanent,false|date',
                'end_date' => 'required_if:is_permanent,false|date|after_or_equal:start_date',
                'streak_enabled' => 'boolean',
                'required_days' => 'nullable|integer',
                'bonus_points' => 'nullable|integer',
                'translate_locales' => 'nullable|array',
                'translate_locales.*' => 'string|max:200',
                'module' => 'nullable|string|in:' . implode(',', array_keys(config('quest_modules'))),
            ]);

            DB::beginTransaction();

            $this->validateConfig($data['config']);

            if ($data['config']['type'] === 'game_review') {

                $minRating = $data['config']['min_rating'] ?? null;

                if ($minRating < 1 || $minRating > 5) {
                    throw ValidationException::withMessages([
                        'config.min_rating' => 'Rating must be between 1 and 5'
                    ]);
                }

                if (isset($data['config']['target_count']) && $data['config']['target_count'] < 1) {
                    throw ValidationException::withMessages([
                        'config.target_count' => 'Target count must be greater than 0'
                    ]);
                }
             }

            $originalBaseFields = [
                'title' => $quest->getOriginal('title') ?? $quest->title ?? '',
                'description' => $quest->getOriginal('description') ?? $quest->description ?? '',
            ];

            $imageKey = $quest->image;
            if ($request->hasFile('image')) {
                if (!empty($quest->image)) {
                    $this->storage->delete($quest->image);
                }
                $imageKey = $this->storage->putFile('quests', $request->file('image'));
            }

            $quest->update([
                'title' => $data['title'],
                'slug' => Str::slug($data['title']),
                'description' => $data['description'] ?? null,
                'image' => $request->hasFile('image') ? $imageKey : $quest->image,
                'type' => $data['type'],
                'points' => $data['type'] === 'simple' ? ($data['points'] ?? 0) : 0,
                'button_text' => $data['button_text'] ?? null,
                'platform' => $data['platform'] ?? null,
                'action_type' => $data['action_type'] ?? null,
                'category' => $data['category'],
                'config' => $data['config'] ?? null,
                'is_permanent' => $data['is_permanent'] ?? false,
                'start_date' => $data['is_permanent'] ?? false ? null : ($data['start_date'] ?? null),
                'end_date' => $data['is_permanent'] ?? false ? null : ($data['end_date'] ?? null),
                'auto_approval' => false,
                'is_active' => $data['is_active'] ?? true,
                'streak_enabled' => $data['streak_enabled'] ?? false,
                'required_days' => $data['required_days'] ?? null,
                'bonus_points' => $data['bonus_points'] ?? null,
                'module' => $data['module'] ?? null,
            ]);

            TranslationHelper::updateLiteralsFromConfig($quest, $request);

            $translateLocales = $data['translate_locales'] ?? [];
            if (!empty($translateLocales)) {
                $this->syncQuestTranslations($quest, $translateLocales, $originalBaseFields);
            }

            $quest->setAttribute('translated_languages', $quest->getAvailableTranslationLocales());
            DB::commit();

            return ApiResponse::success($quest->load('subtasks'), $this->translationService->getTranslationForApiResponse('quest_updated', 'messages'));
        } catch (ValidationException $e) {
            DB::rollBack();
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ": Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }


    /**
     * Validate config based on config type
     */
    public static function validateConfig(array $config)
    {
        Log::debug(__METHOD__ . " - Starting config validation", ['config' => $config]);

        $rules = Config::get("quest_config.config_types");
        Log::debug(__METHOD__ . " - Loaded config rules", ['rules' => $rules]);

        if (!isset($config['type'])) {
            Log::error(__METHOD__ . " - Missing 'type' in config", ['config' => $config]);
            throw ValidationException::withMessages([
                'config.type' => 'The config.type field is required.'
            ]);
        }

        $type = $config['type'];
        Log::debug(__METHOD__ . " - Validating type", ['type' => $type]);

        if (!isset($rules[$type])) {
            Log::error(__METHOD__ . " - Invalid config type", ['type' => $type]);
            throw ValidationException::withMessages([
                'config.type' => "Invalid config type: {$type}"
            ]);
        }

        $requiredFields = $rules[$type]['required_fields'] ?? [];
        Log::debug(__METHOD__ . " - Required fields for type '{$type}'", ['required_fields' => $requiredFields]);

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $config) || empty($config[$field])) {
                Log::warning(__METHOD__ . " - Missing or empty required field", [
                    'type' => $type,
                    'field' => $field,
                    'config' => $config
                ]);
                throw ValidationException::withMessages([
                    "config.{$field}" => "The config field '{$field}' is required for type '{$type}'"
                ]);
            }
        }

        Log::debug(__METHOD__ . " - Config validation passed", ['type' => $type]);
        return true;
    }


    /**
     * Get quest configuration types
     */
    public function getConfig(Request $request)
    {
        $type = $request->query('type');
        $rules = Config::get("quest_config.config_types");
        if ($type) {
            if (!isset($rules[$type])) {
                return response()->json(['error' => 'Invalid quest type'], 404);
            }
            return ApiResponse::success([
                'type' => $type,
                'rules' => $rules[$type],
            ], 'Quest configuration type fetched successfully');
        }
        return ApiResponse::success($rules, $this->translationService->getTranslationForApiResponse('quest_config_fetched', 'messages'));
    }



    /**
     * Delete quest (soft delete)
     */
    public function destroy($id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Deleting quest...", ['id' => $id]);

        try {
            $quest = Quest::findOrFail($id);
            $quest->forceDelete();

            Log::info(__METHOD__ . "(" . __LINE__ . "): Quest deleted successfully.", ['id' => $id]);
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('quest_deleted', 'messages'));
        } catch (ModelNotFoundException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Quest not found for delete.", ['id' => $id]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('quest_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to delete quest.", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    /**
     * List of quest completions pending approval
     */
    public function approvalList(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching pending quest completions for admin...");

        try {
            $request->validate([
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'status' => 'sometimes|in:pending,approved,rejected',
                'search' => 'sometimes|string|max:255',
            ]);

            $status = $request->get('status', 'pending');

            $query = QuestCompletion::with(['user:id,name,email', 'quest:id,title,points'])
                ->when($request->filled('status'), fn($q) => $q->where('status', $request->status))
                ->when(!$request->filled('status'), fn($q) => $q->where('status', $status))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $search = $request->get('search');
                    $q->whereHas('user', fn($u) => $u->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                        ->orWhereHas('quest', fn($qu) => $qu->where('title', 'like', "%{$search}%"));
                })
                ->orderByDesc('created_at')
                ->paginate($request->get('per_page', 15));

            $expiry = config('app.aws_temp_url_expires', '+10 minutes');
            // Generate signed URLs for proof screenshots
            $query->getCollection()->transform(function ($completion) use ($expiry) {
                if (!empty($completion->proof_screenshot)) {
                    try {
                        $completion->proof_screenshot_url = $this->storage->presignedDownloadUrl(
                            $completion->proof_screenshot,
                            $expiry
                        );
                    } catch (\Throwable $e) {
                        Log::warning(__METHOD__ . "(" . __LINE__ . "): Failed to create presigned URL.", [
                            'completion_id' => $completion->id,
                            'path' => $completion->proof_screenshot,
                            'error' => $e->getMessage(),
                        ]);
                        $completion->proof_screenshot_url = null;
                    }
                } else {
                    $completion->proof_screenshot_url = null;
                }

                return $completion;
            });

            return ApiResponse::success($query, $this->translationService->getTranslationForApiResponse('approval_list_fetched', 'messages'));
        } catch (ValidationException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed to fetch approval list", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }


    /**
     * Update quest completion status (approve/reject)
     */
    public function updateStatus(Request $request, $completionId)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Admin updating quest completion status", ['id' => $completionId]);

        try {
            $request->validate([
                'status' => 'required|in:approved,rejected',
                'remarks' => 'nullable|string|max:500',
            ]);

            $completion = QuestCompletion::with(['quest', 'user'])->findOrFail($completionId);
            $questData = [
                'id'          => $completion->quest->id,
                'title'       => $completion->quest->getOriginal('title'),
                'description' => $completion->quest->getOriginal('description'),
                'points'      => $completion->quest->points,
            ];

            if ($completion->status !== 'pending') {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('quest_already_processed', 'messages'), 400);
            }

            $questPoints = $completion->quest->points ?? 0;

            DB::transaction(function () use ($completion, $request, $questPoints) {
                // --- Update completion status ---
                $completion->update([
                    'status' => $request->status,
                    'approved_by' => auth()->id(),
                    'approved_at' => now(),
                    'remarks' => $request->remarks,
                ]);

                if ($request->status === 'approved') {
                    // --- Reward user ---
                    RewardPointsHistory::create([
                        'user_id' => $completion->user_id,
                        'quest_id' => $completion->quest_id,
                        'points' => $questPoints,
                        'type' => 'earn',
                        'points_left' => $questPoints,
                        'points_used' => 0,
                        'status' => 'inactive',
                    ]);
                    DB::table('notifications')->insert([
                        'id' => Str::uuid(),
                        'type' => 'quest.approved',
                        'notifiable_type' => \App\Models\User::class,
                        'notifiable_id' => $completion->user_id,
                        'data' => json_encode([
                            'message' => "Your quest \"{$completion->quest->title}\" has been approved!",
                            'quest' => $completion->quest,
                        ]),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('notifications')->insert([
                        'id' => Str::uuid(),
                        'type' => 'quest.rejected',
                        'notifiable_type' => \App\Models\User::class,
                        'notifiable_id' => $completion->user_id,
                        'data' => json_encode([
                            'message' => "Your quest \"{$completion->quest->title}\" has been rejected.",
                            'quest' => $completion->quest,
                            'remarks' => $request->remarks,
                        ]),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            // send event for real-time notification updates
            if ($request->status === 'approved') {
                event(new NotifyQuestApproved($completion->user_id, $questData));
            } else {
                event(new NotifyQuestRejected($completion->user_id, $questData));
            }

            $msg = $request->status === 'approved'
                ? 'Quest approved successfully'
                : 'Quest rejected successfully';

            return ApiResponse::success(null, $msg);
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . ": Validation failed", ['errors' => $e->errors()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . ": Failed to update quest completion status", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 500);
        }
    }

    public function updateTranslations(Request $request, $id)
    {
        Log::debug(__METHOD__ . "(" . __LINE__ . ") : Entering updateTranslations for Quest");

        try {
            DB::beginTransaction();

            // Fetch quest or fail
            $quest = Quest::findOrFail($id);
            $locale = App::getLocale(); // locale handled by middleware

            // Validate input
            $data = $request->validate([
                'title' => 'sometimes|string|max:255',
                'description' => 'sometimes|string',
            ]);

            // Identify only translatable fields (dynamic, can expand later)
            $translatableFields = ['title', 'description', 'button_text'];
            $baseFields = array_intersect_key($data, array_flip($translatableFields));

            if (!empty($baseFields)) {
                // Create or update translation record
                $translation = $quest->translations()->firstOrCreate([], ['literals' => []]);
                $literals = $translation->literals ?? [];

                // Merge new locale fields
                $literals[$locale] = array_merge($literals[$locale] ?? [], $baseFields);

                // Save back
                $translation->update(['literals' => $literals]);
            }

            DB::commit();

            // Reload with updated translations
            $quest->load('translations');
            $quest->applyTranslations();

            Log::info(__METHOD__ . "(" . __LINE__ . ") : Quest translations updated", [
                'quest_id' => $quest->id,
                'locale' => $locale,
                'fields' => $baseFields,
            ]);

            return ApiResponse::success($quest, $this->translationService->getTranslationForApiResponse('quest_translations_updated', 'messages'));
        } catch (ValidationException $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Validation failed - " . json_encode($e->errors()));
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'), 422, $e->errors()); // Validation errors are in the array
        } catch (ModelNotFoundException $e) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('quest_not_found', 'messages'), 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error(__METHOD__ . "(" . __LINE__ . ") : Error - " . $e->getMessage());
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Remove all translations for a single locale for the given quest.
     * Does not delete translation row; removes only the given locale from literals.
     */
    public function deleteTranslationsForLocale(Quest $quest, string $locale)
    {
        try {
            $locale = strtolower($locale);
            if (strlen($locale) < 2) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('invalid_locale', 'messages') ?? 'Invalid locale.', 422);
            }

            $updated = 0;
            if ($this->moduleTranslationService->removeLocaleForReference(Quest::class, $quest->getKey(), $locale)) {
                $updated++;
            }

            return ApiResponse::success(
                ['updated' => $updated, 'locale' => $locale],
                $this->translationService->getTranslationForApiResponse('quest_translations_locale_removed', 'messages')
                    ?? 'All translations for this language have been removed.'
            );
        } catch (\Exception $e) {
            Log::error(__METHOD__ . ': Delete quest translations for locale error: ' . $e->getMessage(), [
                'quest_id' => $quest->getKey(),
                'locale' => $locale ?? null,
            ]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages') ?? $e->getMessage(),
                500
            );
        }
    }

    /**
     * Sync quest translatable fields (title, description) to target locales via ModuleTranslationService.
     * Same pattern as GameController::syncGameTranslations; Quest has only base fields (no nested translatable relations).
     */
    private function syncQuestTranslations(Quest $quest, array $targetLocales, ?array $originalBaseFields = null): void
    {
        $targetLocales = array_map(fn($l) => $l === 'cn' ? 'zh' : $l, $targetLocales);
        $targetLocales = array_values(array_unique(array_merge(['en'], $targetLocales)));

        $baseFields = array_filter([
            'title' => $quest->getOriginal('title') ?? $quest->title ?? '',
            'description' => $quest->getOriginal('description') ?? $quest->description ?? '',
        ], fn($v) => $v !== null && $v !== '');

        if (!empty($baseFields)) {
            $this->moduleTranslationService->syncTranslations(
                $quest,
                $baseFields,
                $targetLocales,
                $originalBaseFields,
                ['preserve_html' => true, 'context' => 'quest']
            );
        }
    }
}
