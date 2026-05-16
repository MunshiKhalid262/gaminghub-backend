<?php

namespace Database\Seeders;

use App\Events\UserRewarded;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\User;
use App\Models\League;
use App\Models\LeagueGroup;
use App\Models\LeagueGroupUser;
use App\Models\RewardPointsHistory;

class LeagueWeeklyArchitectureSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting League Weekly Architecture Seeding');

        DB::transaction(function () {

            /* ----------------------------------------------------
             | 1. Load leagues and map by name
             ---------------------------------------------------- */
            $leagues = League::where('is_active', true)
                ->with('rule')
                ->get()
                ->keyBy('name');

            if ($leagues->isEmpty()) {
                Log::warning('No active leagues found');
                return;
            }

            /* ----------------------------------------------------
             | 2. Week Window
             ---------------------------------------------------- */
            $weekStart = now()->startOfWeek()->toDateString();
            $weekEnd   = now()->endOfWeek()->toDateString();

            $weekStartTs = Carbon::parse($weekStart)->timestamp;
            $weekEndTs   = Carbon::parse($weekEnd)->timestamp;

            /* ----------------------------------------------------
             | 3. Load Existing Weekly Groups
             ---------------------------------------------------- */
            $groups = LeagueGroup::where('season_type', 'weekly')
                ->whereDate('week_start', $weekStart)
                ->whereDate('week_end', $weekEnd)
                ->get()
                ->groupBy('league_id');

            /* ----------------------------------------------------
             | 4. Preload Group Counts (UUID SAFE)
             ---------------------------------------------------- */
            $groupCounts = LeagueGroupUser::select('league_group_id', DB::raw('count(*) as total'))
                ->groupBy('league_group_id')
                ->pluck('total', 'league_group_id')
                ->mapWithKeys(fn($count, $id) => [(string)$id => $count])
                ->toArray();

            /* ----------------------------------------------------
             | 5. Create Users in Chunks
             ---------------------------------------------------- */
            $totalUsers = 500;
            $chunkSize  = 100;

            for ($start = 1; $start <= $totalUsers; $start += $chunkSize) {

                $end = min($start + $chunkSize - 1, $totalUsers);

                for ($i = $start; $i <= $end; $i++) {

                    $email = "league_test_user{$i}@test.com";
                    $lifetimePoints = match (true) {
                        $i <= 100 => rand(50, 150),
                        $i <= 200 => rand(150, 250),
                        $i <= 350 => rand(250, 350),
                        default => rand(350, 500),
                    };

                    $user = User::updateOrCreate(
                        ['email' => $email],
                        [
                            'role'              => 'User',
                            'name'              => "League Test User {$i}",
                            'password'          => Hash::make('password'),
                            'status'            => 'active',
                            'reward_points'     => $lifetimePoints,
                            'email_verified_at' => now()
                        ]
                    );

                    /* ----------------------------------------------------
                     | Assign League by Distribution
                     ---------------------------------------------------- */
                    $leagueName = match (true) {
                        $lifetimePoints <= 199 => 'Bronze',
                        $lifetimePoints <= 250 => 'Silver',
                        $lifetimePoints <= 350 => 'Gold',
                        default => 'Diamond',
                    };

                    $league = $leagues[$leagueName] ?? null;

                    if (!$league) {
                        Log::error("League '{$leagueName}' not found");
                        continue;
                    }

                    $user->league_id = $league->id;
                    $user->saveQuietly();

                    $groupSize = $league->rule->group_size ?? 50;

                    if (!isset($groups[$league->id])) {
                        $groups[$league->id] = collect();
                    }

                    /* ----------------------------------------------------
                     | Find available group
                     ---------------------------------------------------- */
                    $group = $groups[$league->id]
                        ->first(function ($g) use (&$groupCounts, $groupSize) {

                            $key = (string)$g->id;
                            $count = $groupCounts[$key] ?? 0;

                            if ($count < $groupSize) {
                                $groupCounts[$key] = $count + 1;
                                return true;
                            }

                            return false;
                        });

                    /* ----------------------------------------------------
                     | Create new group if needed
                     ---------------------------------------------------- */
                    if (!$group) {

                        $group = LeagueGroup::create([
                            'id'         => Str::uuid(),
                            'league_id'  => $league->id,
                            'season_type' => 'weekly',
                            'week_start' => $weekStart,
                            'week_end'   => $weekEnd,
                            'max_users'  => $groupSize,
                            'status'     => 'active',
                        ]);

                        $groups[$league->id]->push($group);
                        $groupCounts[(string)$group->id] = 1;

                        Log::info("Created group {$group->id} for {$league->name}");
                    }

                    /* ----------------------------------------------------
                     | Attach user to group
                     ---------------------------------------------------- */
                    LeagueGroupUser::updateOrCreate(
                        [
                            'league_group_id' => $group->id,
                            'user_id'         => $user->id,
                        ],
                        [
                            'league_id'     => $league->id,
                            'weekly_points' => 0,
                            'final_rank'    => null,
                            'status'        => 'stayed',
                        ]
                    );

                    /* ----------------------------------------------------
                     | Weekly Rewards Simulation
                     ---------------------------------------------------- */
                    RewardPointsHistory::where('user_id', $user->id)
                        ->whereBetween('created_at', [
                            Carbon::parse($weekStart)->startOfDay(),
                            Carbon::parse($weekEnd)->endOfDay()
                        ])
                        ->delete();

                    $remaining = $lifetimePoints;
                    $parts = rand(2, 3);

                    for ($k = 1; $k <= $parts; $k++) {

                        if ($k === $parts) {
                            $points = $remaining;
                        } else {
                            $max = intval($remaining / ($parts - $k + 1));
                            $points = rand(1, max(1, $max));
                        }

                        $remaining -= $points;

                        $reward = RewardPointsHistory::create([
                            'user_id'     => $user->id,
                            'quest_id'    => null,
                            'points'      => $points,
                            'points_left' => $points,
                            'points_used' => 0,
                            'type'        => 'earn',
                            'status'      => 'active',
                            'created_at'  => Carbon::createFromTimestamp(
                                rand($weekStartTs, $weekEndTs)
                            )
                        ]);

                        event(new UserRewarded(
                            $user->id,
                            $reward->id,
                            $points,
                            "Seeder Lifetime Split"
                        ));
                    }
                }

                Log::info("Processed users {$start} → {$end}");
            }
        });

        Log::info('League Weekly Architecture Seeding Completed');
    }
}
