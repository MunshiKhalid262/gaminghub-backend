<?php

namespace App\Services\League;

use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LeagueGroupAssignmentService
{
    public function assignToCurrentWeek(User $user): void
    {
        if (! $user->league_id) {
            return;
        }

        [$weekStart, $weekEnd] = $this->getWeekWindow();

        DB::transaction(function () use ($user, $weekStart, $weekEnd) {

            // Idempotency: already assigned?
            $alreadyAssigned = LeagueGroupUser::where('user_id', $user->id)
                ->whereHas('group', fn ($q) =>
                    $q->where('week_start', $weekStart)
                )
                ->exists();

            if ($alreadyAssigned) {
                return;
            }

            // Find available group
            $group = LeagueGroup::where('league_id', $user->league_id)
                ->where('season_type', 'weekly')
                ->where('week_start', $weekStart)
                ->where('status', 'active')
                ->whereRaw(
                    '(select count(*) from league_group_users where league_group_id = league_groups.id) < max_users'
                )
                ->orderBy('created_at')
                ->lockForUpdate()
                ->first();

            // Optional: auto-create group if full
            if (! $group) {
                $group = LeagueGroup::create([
                    'id'         => Str::uuid(),
                    'league_id'  => $user->league_id,
                    'season_type'=> 'weekly',
                    'week_start' => $weekStart,
                    'week_end'   => $weekEnd,
                    'max_users'  => $user->league->rule->group_size,
                    'status'     => 'active',
                ]);
            }

            LeagueGroupUser::create([
                'id'              => Str::uuid(),
                'league_group_id' => $group->id,
                'league_id'       => $user->league_id,
                'user_id'         => $user->id,
                'weekly_points'   => 0,
                'status'          => 'stayed',
            ]);

            Log::info('User assigned to weekly league group', [
                'user_id' => $user->id,
                'group'   => $group->id,
                'week'    => $weekStart,
            ]);
        });
    }

    private function getWeekWindow(): array
    {
        return [
            Carbon::now()->startOfWeek()->toDateString(),
            Carbon::now()->endOfWeek()->toDateString(),
        ];
    }
}
