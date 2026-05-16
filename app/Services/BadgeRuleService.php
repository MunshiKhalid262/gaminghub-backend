<?php

namespace App\Services;

use App\Events\NotifyBadgeEarned;
use App\Models\Badge;
use App\Models\ForumTopic;
use App\Models\UserBadge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class BadgeRuleService
{
    public function evaluate(string $trigger, string $userId): void
    {
        Log::info('Evaluating badges', compact('trigger', 'userId'));

        $badges = Badge::where('trigger', $trigger)
            ->where('is_auto', true)
            ->where('is_active', true)
            ->get();

        Log::info("Found {$badges->count()} badges to evaluate");

        foreach ($badges as $badge) {
            if ($this->alreadyAssigned($badge->id, $userId)) {
                continue;
            }

            if ($this->passesRules($badge, $userId)) {
                $this->assignBadge($badge->id, $userId);
            }
        }
    }

    private function getRules(Badge $badge): array
    {
        $rules = $badge->rules ?? [];

        // Handle array-wrapped format [{"count": 10}] → {"count": 10}
        if (isset($rules[0]) && is_array($rules[0])) {
            return $rules[0];
        }

        return $rules;
    }

    private function passesRules(Badge $badge, string $userId): bool
    {
        $rules = $this->getRules($badge);

        $result = match ($badge->trigger) {
            'topic_approved' => ForumTopic::approved()
                ->where('user_id', $userId)
                ->count() >= ($rules['count'] ?? 1),

            'comment_created' => DB::table('forum_comments')
                ->where('user_id', $userId)
                ->where('is_hidden', false)
                ->where('is_flagged', false)
                ->count() >= ($rules['count'] ?? 1),

            'vote_received' => DB::table('forum_topics')
                ->where('user_id', $userId)
                ->sum(DB::raw('upvote_count - downvote_count'))
                >= ($rules['votes'] ?? 1),

            default => false,
        };

        Log::info('Badge rule evaluated', ['data' => [
            'badge_id'       => $badge->id,
            'trigger'        => $badge->trigger,
            'rules_raw'      => $badge->rules,   // log raw to debug
            'rules_resolved' => $rules,          // log resolved to confirm
            'result'         => $result,
        ]]);

        return $result;
    }

    // BadgeRuleService.php

    private function assignBadge(string $badgeId, string $userId): void
    {
        DB::transaction(function () use ($badgeId, $userId) {
            // Pessimistic lock — only one process proceeds at a time
            $alreadyExists = UserBadge::where('badge_id', $badgeId)
                ->where('user_id', $userId)
                ->lockForUpdate()   // ✅ prevents race condition
                ->exists();

            if ($alreadyExists) {
                return;
            }

            UserBadge::create([
                'id'          => Str::uuid(),
                'user_id'     => $userId,
                'badge_id'    => $badgeId,
                'assigned_by' => null,
                'assigned_at' => now(),
            ]);

            $badge = Badge::find($badgeId);

            event(new NotifyBadgeEarned($userId, [
                'badge_id' => $badge->id,
                'code'     => $badge->code,
                'name'     => $badge->name,
                'icon'     => $badge->icon ?? null,
            ]));

            Log::info('Badge assigned', compact('badgeId', 'userId'));
        });
    }

    private function alreadyAssigned(string $badgeId, string $userId): bool
    {
        $exists = UserBadge::where('badge_id', $badgeId)
            ->where('user_id', $userId)
            ->exists();

        Log::info('Checked badge assignment', compact('badgeId', 'userId', 'exists'));

        return $exists;
    }
}
