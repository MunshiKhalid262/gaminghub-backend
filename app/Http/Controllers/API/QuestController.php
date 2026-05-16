<?php

namespace App\Http\Controllers\API;

use App\Events\UserRewarded;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\{Quest, QuestSubtask, QuestCompletion, RewardPointsHistory, User};
use App\Helpers\ApiResponse;
use Illuminate\Validation\ValidationException;
use App\Services\Storage\S3StorageService;
use App\Services\TranslationService;
use App\Services\QuestService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use App\Helpers\TranslationHelper;
use App\Helpers\DbHelper;
use App\Services\Quest\QuestVerificationResolver;

class QuestController extends Controller
{
    protected S3StorageService $storage;
    protected TranslationService $translationService;
    protected QuestService $questService;

    public function __construct(S3StorageService $storage, TranslationService $translationService, QuestService $questService)
    {
        $this->storage = $storage;
        $this->translationService = $translationService;
        $this->questService = $questService;
    }
    /**
     * List quests with filtering, searching, and pagination
     */
    public function index(Request $request)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Fetching quest list...");

        try {
            $user = auth('sanctum')->user() ?? null;

            $request->validate([
                'per_page'    => 'sometimes|integer|min:1|max:100',
                'page'        => 'sometimes|integer|min:1',
                'search'      => 'sometimes|string|max:255',
                'category'    => 'sometimes|string|max:255',
                'user_status' => 'sometimes|in:available,awaited,finished,expired',
            ]);

            $quests = $this->questService->getQuestList($request, $user);

            Log::info(__METHOD__ . "(" . __LINE__ . "): Translations applied successfully.", [
                'count' => $quests->count()
            ]);

            return ApiResponse::success(
                $quests,
                $this->translationService->getTranslationForApiResponse('quest_list_fetched', 'messages')
            );
        } catch (ValidationException $e) {
            Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for quest list.", ['errors' => $e->errors()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Failed to fetch quests.", ['error' => $e->getMessage()]);
            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                500
            );
        }
    }
    /**
     * perform a quest by social auto verification or by submitting proof (screenshot or URL)
     */

    public function claim(Request $request, $questId)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): User attempting to claim quest", ['quest_id' => $questId]);

        try {
            DB::beginTransaction();

            $user = User::find($request->user('sanctum')->id);
            $quest = Quest::findOrFail($questId);
            $platform = strtolower($quest->platform);
            $config = $quest->config ?? [];
            $actionType = isset($config['type']) ? $config['type'] : null;

            if ($quest->category !== 'Daily Challenge' && !in_array($actionType, ['link_account', 'followers_count', 'following_count', 'first_post', 'first_comment', 'first_stream'])) {
                $request->validate([
                    'proof_screenshot' => 'required|image|mimes:jpg,jpeg,png|max:2048',
                    'proof_url' => 'nullable|url|max:255',
                ]);
            }

            // ✅ DAILY CHALLENGE (UNCHANGED)
            if ($quest->category === 'Daily Challenge') {

                $alreadyClaimedToday = QuestCompletion::where('quest_id', $questId)
                    ->where('user_id', $user->id)
                    ->where('is_bonus_claim', false)
                    ->whereDate('claimed_at', now()->toDateString())
                    ->exists();

                if ($alreadyClaimedToday) {
                    DB::rollBack();
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('daily_challenge_once_per_day', 'messages'),
                        400
                    );
                }

                $completion = DbHelper::createQuestCompletion($user, $questId);
                DbHelper::rewardUser($user, $quest);
            }

            // ✅ 🔥 REFACTORED VERIFICATION BLOCK
            elseif (in_array($actionType, [
                'followers_count',
                'following_count',
                'first_post',
                'first_comment',
                'first_stream'
            ])) {

                $resolver = app(QuestVerificationResolver::class);

                try {
                    $verifier = $resolver->resolve($quest->module, $actionType);

                    $isValid = $verifier->verify($user, $quest, $config);

                    if (!$isValid) {
                        DB::rollBack();

                        return ApiResponse::error(
                            $this->translationService->getTranslationForApiResponse(
                                $verifier->getErrorMessageKey(),
                                'messages'
                            ),
                            400
                        );
                    }

                    // Verification passed, create completion and reward user
                    $completion = DbHelper::createQuestCompletion($user, $questId);
                    DbHelper::rewardUser($user, $quest);
                } catch (\Throwable $e) {

                    DB::rollBack();

                    Log::error(__METHOD__ . ": Verification failed", [
                        'module' => $quest->module,
                        'type' => $actionType,
                        'error' => $e->getMessage()
                    ]);

                    return ApiResponse::error('Verification system error', 500);
                }
            }

            // ✅ NORMAL FLOW (UNCHANGED)
            else {

                $existing = QuestCompletion::where('quest_id', $questId)
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['pending', 'approved'])
                    ->first();

                if ($existing) {
                    DB::rollBack();
                    return ApiResponse::error(
                        $this->translationService->getTranslationForApiResponse('quest_already_claimed', 'messages'),
                        400
                    );
                }

                $requireSocialVerification = in_array($platform, ['twitter', 'discord', 'twitch', 'telegram'])
                    && in_array($actionType, ['link_account']);

                if ($requireSocialVerification) {
                    return app(\App\Http\Controllers\API\SocialLinkController::class)
                        ->connect($request->merge(['quest_id' => $questId]), $platform);
                } else {

                    $proofPath = null;

                    if ($request->hasFile('proof_screenshot')) {
                        try {
                            $proofPath = $this->storage->putFile("quest_proofs/{$user->id}", $request->file('proof_screenshot'));
                        } catch (\Throwable $e) {
                            return ApiResponse::error(
                                $this->translationService->getTranslationForApiResponse('failed_to_upload_proof', 'messages'),
                                500
                            );
                        }
                    }
                    // Create completion with proof path and URL
                    $completion = DbHelper::createQuestCompletion(
                        $user,
                        $questId,
                        'pending',
                        $proofPath,
                        $request->proof_url
                    );
                }
            }

            DB::commit();

            $message = match ($completion->status) {
                'pending' => $this->translationService->getTranslationForApiResponse('quest_claimed_awaiting_approval', 'messages'),
                default => $this->translationService->getTranslationForApiResponse('quest_claimed', 'messages'),
            };

            return ApiResponse::success(
                null,
                $message
            );
        } catch (ValidationException $e) {

            DB::rollBack();

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('something_went_wrong', 'messages'),
                422,
                $e->errors()
            );
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . ": Quest claim failed", ['error' => $e->getMessage()]);

            return ApiResponse::error(
                $this->translationService->getTranslationForApiResponse('failed_to_claim_quest', 'messages'),
                500
            );
        }
    }

    /**
     * Finalize quest claim and reward points
     */
    public function finalClaim(Request $request, $completionId)
    {
        Log::info(__METHOD__ . ": User attempting final claim", [
            'completion_id' => $completionId,
            'user_id' => $request->user('sanctum')->id,
        ]);

        try {
            $user = User::find($request->user('sanctum')->id);

            $completion = QuestCompletion::with(['quest'])
                ->where('id', $completionId)
                ->where('user_id', $user->id)
                ->firstOrFail();

            if (!in_array($completion->status, ['approved', 'ready_to_claim'])) {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('quest_not_approved', 'messages'),
                    400
                );
            }

            $reward = RewardPointsHistory::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'quest_id' => $completion->quest_id,
                ],
                [
                    'points' => $completion->quest->points ?? 0,
                    'points_left' => $completion->quest->points ?? 0,
                    'status' => 'inactive',
                ]
            );

            $reward = RewardPointsHistory::where('user_id', $user->id)
                ->where('quest_id', $completion->quest_id)
                ->where('status', 'inactive')
                ->first();

            if (!$reward) {
                return ApiResponse::error($this->translationService->getTranslationForApiResponse('reward_record_not_found', 'messages'), 404);
            }
            if ($reward && $reward->status === 'active') {
                return ApiResponse::error(
                    $this->translationService->getTranslationForApiResponse('reward_already_claimed', 'messages'),
                    400
                );
            }

            $questPoints = $completion->quest->points ?? 0;

            DB::transaction(function () use ($user, $completion, $reward, $questPoints) {
                $reward->update(['status' => 'active']);
                event(new UserRewarded(
                    $user->id,
                    $reward->id,
                    $completion->quest->points,
                    $completion->quest->title
                ));
                $user->increment('reward_points', $questPoints);
                $completion->update([
                    'status' => 'completed',
                    'claimed_at' => now(),
                ]);
            });
            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('reward_claimed', 'messages'));
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            Log::warning(__METHOD__ . ": Quest completion not found for completion ID: " . $completionId);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('quest_completion_not_found', 'messages'), 404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error(__METHOD__ . ": Failed to finalize quest claim", ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_finalize_claim', 'messages'), 500);
        }
    }

    /**
     * Get quest summary for the authenticated user
     */
    public function getQuestSummary(Request $request)
    {
        $user = $request->user('sanctum');
        $now = now();

        try {
            // --- Fetch quests with latest user completion ---
            $quests = Quest::select('id', 'category', 'is_permanent', 'end_date', 'streak_enabled', 'required_days', 'bonus_points', 'points')
                ->with(['completions' => fn($q) => $q->where('user_id', $user->id)->latest()->limit(1)])
                ->where('is_active', true)
                ->get();

            // --- Initialize counters ---
            $totalQuests = $quests->count();
            $completedQuests = 0;
            $availableQuests = 0;
            $questsInProgress = 0;

            $currentStreak = null;
            $daily_challenge_claimed = false;

            // --- Handle Daily Challenge streak ---
            $dailyQuest = $quests->firstWhere('category', 'Daily Challenge');

            if ($dailyQuest && $dailyQuest->streak_enabled) {
                // Last bonus claim (if any)
                $lastBonusClaim = QuestCompletion::where('quest_id', $dailyQuest->id)
                    ->where('user_id', $user->id)
                    ->where('is_bonus_claim', true)
                    ->latest('claimed_at')
                    ->first();

                // Completions since last bonus claim
                $attemptCompleted = QuestCompletion::where('quest_id', $dailyQuest->id)
                    ->where('user_id', $user->id)
                    ->where('is_bonus_claim', false)
                    ->when($lastBonusClaim, fn($q) => $q->where('claimed_at', '>', $lastBonusClaim->claimed_at))
                    ->count();


                // If lastBonusClaim exists but claimed today, reset attempt count
                if ($lastBonusClaim && Carbon::parse($lastBonusClaim->claimed_at)->isToday()) {
                    $attemptCompleted = 0;
                }

                $attemptNeeded = $dailyQuest->required_days ?? 7;

                $claimedAt = null;

                // Check if daily challenge claimed today
                $daily_challenge_claimed = QuestCompletion::where('user_id', $user->id)
                    ->where('quest_id', $dailyQuest->id)
                    ->where('is_bonus_claim', false)
                    ->latest()
                    ->first();

                if ($daily_challenge_claimed) {
                    $claimedAt = $daily_challenge_claimed->claimed_at;
                    $daily_challenge_claimed = false; // reset to false, will set to true if claimed within last 24 hours
                    // Check if within last 24 hours
                    if (Carbon::parse($claimedAt)->gt(now()->subHours(24))) {
                        $daily_challenge_claimed = true;
                    }
                }

                // Ready to claim bonus
                $readyToClaim = $attemptCompleted >= $attemptNeeded;

                $currentStreak = [
                    'quest_id' => $dailyQuest->id,
                    'attempt_needed' => $attemptNeeded,
                    'attempt_completed' => $attemptCompleted,
                    'ready_to_claim' => $readyToClaim,
                    'points' => $dailyQuest->bonus_points,
                ];
            }

            // --- Calculate totals & active quests ---
            foreach ($quests as $quest) {
                $completion = $quest->completions->first();
                $questExpired = !$quest->is_permanent && $quest->end_date && Carbon::parse($quest->end_date)->isPast();

                // Skip expired for active stats
                if ($questExpired)
                    continue;

                // Reset daily challenge if last completion before today
                if ($quest->category === 'Daily Challenge' && $completion && Carbon::parse($completion->created_at)->isBefore($now->startOfDay())) {
                    $completion = null;
                }

                if ($completion) {
                    $status = $completion->status;
                    if ($status === 'completed')
                        $completedQuests++;
                    if (in_array($status, ['pending', 'approved']))
                        $questsInProgress++;
                    if ($status === 'approved')
                        $availableQuests++; // ready to claim
                } else {
                    $availableQuests++; // available but not started
                }
            }

            // --- Prepare response ---
            $data = [
                'total_progress' => [
                    'total_quests' => $totalQuests,
                    'completed_quests' => $completedQuests,
                ],
                'active_quests' => [
                    'available_quests' => $availableQuests,
                    'quests_in_progress' => $questsInProgress,
                ],
                'current_streak' => $currentStreak,
                'daily_challenge' => [
                    'daily_challenge_claimed' => $daily_challenge_claimed ?? false,
                    'claimed_at' => $claimedAt ?? null,
                    'points' => $dailyQuest->points ?? null,
                ]
            ];

            return ApiResponse::success($data, $this->translationService->getTranslationForApiResponse('quest_summary_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . '(' . __LINE__ . '): Failed to fetch quest summary.', ['error' => $e->getMessage()]);
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('failed_to_fetch_quest_summary', 'messages'), 500);
        }
    }

    public function streakBonusClaim(Request $request, $questId)
    {
        $user = $request->user('sanctum');
        $quest = Quest::findOrFail($questId);

        if (!$quest->streak_enabled) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('no_bonus_rewards', 'messages'), 400);
        }

        // Check streak completion
        $attempts = QuestCompletion::where('quest_id', $questId)
            ->where('user_id', $user->id)
            ->where('is_bonus_claim', false)
            ->count();

        if ($attempts < $quest->required_days) {
            return ApiResponse::error($this->translationService->getTranslationForApiResponse('not_enough_streak_attempts', 'messages'), 400);
        }

        DB::transaction(function () use ($user, $quest) {
            // Create a new completion record for bonus
            QuestCompletion::create([
                'user_id' => $user->id,
                'quest_id' => $quest->id,
                'status' => 'completed',
                'is_bonus_claim' => true,
                'claimed_at' => now(),
            ]);

            // --- Reward user ---
            $reward = RewardPointsHistory::create([
                'user_id' => $user->id,
                'quest_id' => $quest->id,
                'points' => $quest->bonus_points,
                'type' => 'earn',
                'points_left' => $quest->bonus_points,
                'points_used' => 0,
            ]);

            event(new UserRewarded(
                $user->id,
                $reward->id,
                $quest->points,
                $quest->title
            ));

            // Add bonus points
            $user->increment('reward_points', $quest->bonus_points ?? 0);
        });

        return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('bonus_reward_claimed', 'messages'));
    }
}
