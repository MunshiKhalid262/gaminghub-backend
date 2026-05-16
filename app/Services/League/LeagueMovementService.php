<?php

namespace App\Services\League;

use App\Models\League;
use App\Models\LeagueGroupUser;
use App\Events\UserPromoted;
use App\Events\UserDemoted;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeagueMovementService
{
    public function apply(
        LeagueGroupUser $groupUser,
        League $league,
        int $rank,
        int $position,
        int $totalUsers,
        ?League $nextLeague,
        ?League $prevLeague,
        int $lifetimePoints = 0
    ): array {
        Log::info("Applying league movement for user_id: {$groupUser->user_id} in league_group_id: {$groupUser->league_group_id}, current league: {$league->name}, rank: {$rank}, position: {$position}, total users: {$totalUsers}, lifetime points: {$lifetimePoints}");
        $rule = $league->rule;
        Log::info("League rule for league_id: {$league->id} - promote_count: {$rule->promote_count}, demote_count: {$rule->demote_count}, min_points: {$rule->min_weekly_points}");
        $user = $groupUser->user;
        $group = $groupUser->group;
        $requiredXp = $rule->min_weekly_points ?? 0;
        Log::info("Required lifetime points for promotion in league_id: {$league->id} is {$requiredXp}");
        $demoteCount = max(0, min($rule->demote_count, $totalUsers));
        Log::info("Calculated demote count for league_id: {$league->id} is {$demoteCount} based on total users: {$totalUsers}");

        $status = 'stayed';
        $event = null;
        $blocked = false;
        $blockReason = null;

        $intended = 'stayed';

        if ($rank <= $rule->promote_count) {
            Log::info("User_id: {$groupUser->user_id} is within promote rank for league_id: {$league->id}, intended action: promote");
            $intended = 'promoted';
        } elseif ($league->level > 1 && $position > ($totalUsers - $demoteCount)) {
            Log::info("User_id: {$groupUser->user_id} is within demote rank for league_id: {$league->id}, intended action: demote");
            $intended = 'demoted';
        }

        if ($intended === 'promoted' && $lifetimePoints < $requiredXp) {
            $blocked = true;
            $blockReason = 'MIN_LIFETIME_XP_NOT_MET';
            Log::info("User_id: {$groupUser->user_id} does not meet lifetime points requirement for promotion, required: {$requiredXp}, actual: {$lifetimePoints}");
        }

        if (!$blocked && $intended === 'promoted') {
            Log::info("Attempting to promote user_id: {$groupUser->user_id} from league_id: {$league->id}");
            if ($nextLeague) {
                $user->update(['league_id' => $nextLeague->id]);
                $status = 'promoted';
                $event = new UserPromoted(
                    $user->id,
                    $league->id,
                    $nextLeague->id,
                    $league->name,
                    $nextLeague->name
                );
                Log::info("User_id: {$groupUser->user_id} promoted to league_id: {$nextLeague->id}");
            } else {
                $blocked = true;
                $blockReason = 'NO_HIGHER_LEAGUE';
                Log::info("No higher league available for promotion for user_id: {$groupUser->user_id} in league_id: {$league->id}");
            }
        }

        if (!$blocked && $intended === 'demoted') {
            Log::info("Attempting to demote user_id: {$groupUser->user_id} from league_id: {$league->id}");
            if ($prevLeague) {
                $user->update(['league_id' => $prevLeague->id]);
                $status = 'demoted';
                $event = new UserDemoted(
                    $user->id,
                    $league->id,
                    $prevLeague->id,
                    $league->name,
                    $prevLeague->name
                );
                Log::info("User_id: {$groupUser->user_id} demoted to league_id: {$prevLeague->id}");
            } else {
                $blocked = true;
                $blockReason = 'NO_LOWER_LEAGUE';
                Log::info("No lower league available for demotion for user_id: {$groupUser->user_id} in league_id: {$league->id}");
            }
        }

        $groupUser->update([
            'final_rank' => $rank,
            'status' => $status,
        ]);
        Log::info("Updated league group user record for user_id: {$groupUser->user_id} with final_rank: {$rank} and status: {$status}");

        try {
            $this->auditMovement(
                $groupUser,
                $league,
                $rank,
                $lifetimePoints,
                $intended,
                $status,
                $blockReason
            );
        } catch (\Throwable $e) {
            Log::error('League audit insert failed', [
                'user_id' => $groupUser->user_id,
                'error' => $e->getMessage(),
            ]);
        }

        return compact('status', 'event');
    }

    protected function auditMovement(
        LeagueGroupUser $groupUser,
        League $league,
        int $rank,
        int $lifetimePoints,
        string $intended,
        string $final,
        ?string $blockReason = null
    ): void {
        Log::info("Auditing league movement for user_id: {$groupUser->user_id}, league_id: {$league->id}, rank: {$rank}, intended action: {$intended}, final action: {$final}, block reason: {$blockReason}");
        DB::table('league_movement_audits')->insert([
            'id' => Str::uuid(),
            'user_id' => $groupUser->user_id,
            'league_id' => $league->id,
            'league_group_id' => $groupUser->league_group_id,
            'season_type' => $groupUser->group->season_type,

            'week_start' => $groupUser->group->week_start,
            'week_end'   => $groupUser->group->week_end,

            'rank' => $rank,
            'intended_action' => $intended,
            'final_action' => $final,

            'weekly_points' => $groupUser->weekly_points,
            'lifetime_points' => $lifetimePoints,
            'required_lifetime_points' => $league->rule->min_weekly_points ?? 0,

            'block_reason' => $blockReason,
            'meta' => null,

            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
