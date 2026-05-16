<?php

namespace App\Services;

use App\Helpers\TranslationHelper;
use App\Models\Quest;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Illuminate\Http\Request;

class QuestService
{
    public function __construct(
        protected QuestProgressService $progressService,
        protected QuestModuleResolver  $moduleResolver
    ) {}

    public function getQuestList(Request $request, $user)
    {
        $now = Carbon::now();

        // --- Base Query ---
        $query = Quest::query()
            ->withCount('subtasks')
            ->with([
                'completions' => function ($q) use ($user) {
                    if ($user) {
                        $q->where('user_id', $user->id)
                            ->latest()
                            ->limit(1);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                },
                'subtasks' => function ($q) {
                    $q->select('id', 'quest_id', 'title', 'description', 'points', 'platform', 'action_type', 'button_text', 'config');
                },
            ]);

        // --- Search filter ---
        if ($request->filled('search')) {
            TranslationHelper::applySearch($query, $request->get('search'), ['title', 'description']);
        }

        // --- Category filter ---
        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        // --- Exclude permanently expired quests ---
        $query->where(function ($q) use ($now) {
            $q->where('is_permanent', true)
                ->orWhere(function ($sub) use ($now) {
                    $sub->where('is_permanent', false)
                        ->where('end_date', '>=', $now);
                });
        });

        // Execute inactive quests
        $query->where('is_active', true);

        $quests = $query->orderByDesc('created_at')
            ->with('translations')
            ->paginate($request->get('per_page', 10));

        $quests->getCollection()->each->applyTranslations();

        // --- Compute dynamic user status ---
        $quests->getCollection()->transform(function ($quest) use ($user, $now) {
            return $this->applyQuestUserStatus($quest, $user, $now);
        });

        // --- Filter on computed user_status (in-memory) ---
        if ($request->filled('user_status')) {
            $quests->setCollection(
                $quests->getCollection()->filter(function ($quest) use ($request) {
                    return $quest->user_status === $request->user_status;
                })->values()
            );
        }

        // translations
        $quests->getCollection()->each->applyTranslations();

        return $quests;
    }

    protected function applyQuestUserStatus($quest, $user, Carbon $now)
    {
        $completion  = $quest->completions->first();
        $quest->completion = $completion;
        // ── Module & redirect (no-op when module is null) ──
        $quest->redirect_path = $this->moduleResolver->resolveRedirectPath($quest);
        $questExpired = !$quest->is_permanent && $quest->end_date && Carbon::parse($quest->end_date)->isPast();

        // Reset daily challenge completions if last done before today
        if (
            $quest->category === 'Daily Challenge' &&
            $completion &&
            Carbon::parse($completion->claimed_at)->diffInHours($now) >= 24
        ) {
            $completion = null;
        }

        // Default values
        $quest->button_disabled = false;
        $quest->tooltip_text    = '';
        $quest->button_text     = 'Submit';
        $quest->user_status     = 'available';
        $quest->ready_to_claim  = false;

        // Handle expired quests
        if ($questExpired) {
            $quest->user_status     = 'expired';
            $quest->button_disabled = true;
            $quest->tooltip_text    = 'expired';

            // Handle quests with completion records
        } elseif ($completion) {
            $status = $completion->status;

            $quest->user_status = match ($status) {
                'pending'        => 'awaited',
                'approved',
                'ready_to_claim' => 'claim',
                'completed'      => 'completed',
                'rejected'       => 'available',
                default          => 'available',
            };

            $quest->button_text = match ($status) {
                'pending',
                'approved',
                'ready_to_claim' => 'Claim',
                'completed'      => 'Completed',
                default          => 'Submit',
            };

            switch ($quest->user_status) {
                case 'awaited':
                    $quest->button_disabled = true;
                    $quest->tooltip_text    = "awaited";
                    break;

                case 'completed':
                    $quest->button_disabled = true;
                    $quest->tooltip_text    = "completed";
                    break;

                case 'claim':
                    $quest->ready_to_claim = true;
                    break;

                case 'available':
                    $quest->button_disabled = false;
                    if ($quest->redirect_path) {
                        $quest->button_text  = "Start";
                        $quest->tooltip_text = "available";
                        break;
                    }
                    $quest->tooltip_text    = "available";

                    $config     = $quest->config ?? [];
                    $actionType = $config['type'] ?? null;

                    if ($actionType === 'link_account') {
                        $quest->button_text  = "Link";
                        $quest->tooltip_text = "link_account";
                    } elseif ($quest->category === 'Daily Challenge') {
                        $quest->button_text  = "Claim";
                        $quest->tooltip_text = "daily_challenge";
                    } elseif ($actionType === 'game_review') {
                        $quest->button_text  = "Claim";
                        $quest->tooltip_text = "";
                    }
                    break;
            }

            // Handle quests with no completions
        } else {
            $quest->user_status = 'available';
            $config     = $quest->config ?? [];
            $actionType = $config['type'] ?? null;
            if ($quest->redirect_path) {
                $quest->button_text  = "Start";
                $quest->tooltip_text = "redirect";
            } elseif ($actionType === 'link_account') {
                $quest->button_text  = "Link";
                $quest->tooltip_text = "link_account";
            } elseif ($quest->category === 'Daily Challenge') {
                $quest->button_text  = "Claim";
                $quest->tooltip_text = "daily_challenge";
            } elseif (in_array($actionType, ['followers_count', 'first_post', 'first_comment', 'first_stream', 'following_count'])) {
                $quest->button_text    = "Claim";
                $quest->tooltip_text   = "available";
            } elseif ($actionType === 'game_review') {
                $quest->button_text  = "submit_game_review";
                $quest->tooltip_text = "submit_game_review";
            } else {
                $quest->button_text  = "Submit";
                $quest->tooltip_text = "";
            }
        }

        // Clean up
        if ($quest->subtasks->isEmpty()) {
            unset($quest->subtasks);
        }
        $quest->unsetRelation('completions');

        // -------------------------
        // Progress Calculation Block
        // -------------------------
        $config     = $quest->config ?? [];
        $type       = $config['type'] ?? null;
        $configTypes    = config('quest_config.config_types');
        $completionMode = $configTypes[$type]['completion_mode'] ?? null;

        $quest->progress = null;

        if ($completionMode === 'progress') {
            $quest->progress = $this->progressService->calculate($user, $quest);
        }
        Log::info("Button text before translation: '{$quest->button_text}' for quest ID: {$quest->id}");
        $quest->button_text = TranslationHelper::fetchLocalizeUIstringsForQuests('button', strtolower($quest->button_text));
        Log::info("Button text after translation: '{$quest->button_text}' for quest ID: {$quest->id}");
        if ($quest->user_status === 'completed') {
            $quest->tooltip_text = TranslationHelper::fetchLocalizeUIstringsForQuests('tooltip', strtolower($quest->user_status));
            Log::info("Tooltip text after translation: '{$quest->tooltip_text}' for quest ID: {$quest->id}");
        } else {
            Log::info("Tooltip text before translation: '{$quest->tooltip_text}' for quest ID: {$quest->id}");
        }

        return $quest;
    }
}
