<?php

namespace App\Services;

use App\Helpers\ApiResponse;
use App\Models\LeaderboardRow;
use App\Models\League;
use App\Models\LeagueGroup;
use App\Models\LeagueSeason;
use App\Models\User;
use App\Models\UserLeagueHistory;
use App\Services\League\RankingService;
use App\Services\League\LeagueSeasonService;
use App\Services\Storage\S3StorageService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LeaderboardService
{
    public function __construct(
        protected LeagueSeasonService $seasonService
    ) {}

    /*
    |--------------------------------------------------------------------------
    | ACTIVE SEASON HELPERS
    |--------------------------------------------------------------------------
    */

    protected function getRequestedSeason(
        ?string $seasonId = null
    ): ?LeagueSeason {

        if ($seasonId) {

            return LeagueSeason::query()
                ->where('id', $seasonId)
                ->where('is_active', true)
                ->where('status', 'active')
                ->first();
        }

        return $this->seasonService
            ->getActiveSeasons()
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | USER GROUP LEADERBOARD
    |--------------------------------------------------------------------------
    */

    public function userGroupLeaderboard(
        User $user,
        Carbon $date,
        ?string $seasonId = null
    ) {

        $season = $this->getRequestedSeason(
            $seasonId
        );

        if (!$season) {

            Log::warning(
                __METHOD__ .
                    ': No active season found'
            );

            return $this->publicLeaderboard($user);
        }

        $periodStart = Carbon::parse(
            $season->start_at
        );

        $periodEnd = Carbon::parse(
            $season->end_at
        );

        $group = LeagueGroup::query()
            ->with([
                'league.rule',
            ])
            ->where('season_id', $season->id)
            ->whereHas(
                'users',
                fn($q) =>
                $q->where(
                    'league_group_users.user_id',
                    $user->id
                )
            )
            ->first();

        if (!$group) {

            Log::warning(
                __METHOD__ .
                    ': No league group found',
                [
                    'user_id' => $user->id,
                    'season_id' => $season->id,
                ]
            );

            return $this->publicLeaderboard($user);
        }

        if (!$group->league?->rule) {

            return ApiResponse::error(
                'League configuration missing',
                500
            );
        }

        $isCurrentSeason = $season->status === 'active'
            && $season->is_active;

        $cacheKey = sprintf(
            'league_leaderboard:%s:%s:%s',
            $group->id,
            $season->id,
            $isCurrentSeason
                ? 'current'
                : 'historical'
        );

        $ttl = $isCurrentSeason
            ? now()->addMinutes(5)
            : now()->addHours(24);

        $cached = Cache::remember(
            $cacheKey,
            $ttl,
            function () use (
                $group,
                $season,
                $periodStart,
                $periodEnd,
                $isCurrentSeason
            ) {

                return $isCurrentSeason
                    ? $this->buildCurrentLeaderboard(
                        $group,
                        $season,
                        $periodStart,
                        $periodEnd
                    )
                    : $this->buildHistoricalLeaderboard(
                        $group,
                        $season,
                        $periodStart,
                        $periodEnd
                    );
            }
        );

        return $this->injectAuthUser(
            $cached,
            $user
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CURRENT LEADERBOARD
    |--------------------------------------------------------------------------
    */

    private function buildCurrentLeaderboard(
        LeagueGroup $group,
        LeagueSeason $season,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?int $limit = null
    ) {

        $latest = DB::table('leaderboard as lb1')
            ->select(
                'lb1.user_id',
                'lb1.last_earned_points',
                'lb1.last_activity_time'
            )
            ->whereBetween(
                'leaderboard_date',
                [
                    $periodStart,
                    $periodEnd,
                ]
            )
            ->whereRaw(
                '
                lb1.last_activity_time = (
                    SELECT MAX(lb2.last_activity_time)
                    FROM leaderboard lb2
                    WHERE lb2.user_id = lb1.user_id
                )
                '
            );

        $rows = DB::table('league_group_users as lgu')
            ->join(
                'users as u',
                'u.id',
                '=',
                'lgu.user_id'
            )
            ->leftJoinSub(
                $latest,
                'latest',
                'latest.user_id',
                '=',
                'u.id'
            )
            ->where(
                'lgu.league_group_id',
                $group->id
            )
            ->select(
                'u.id as user_id',
                'u.name',
                'u.avatar',
                DB::raw(
                    'COALESCE(
                        latest.last_earned_points,
                        0
                    ) as last_earned_points'
                ),
                'lgu.weekly_points'
            )
            ->orderByDesc(
                'lgu.weekly_points'
            )
            ->orderBy(
                'latest.last_activity_time'
            )
            ->when(
                $limit,
                fn($q) => $q->limit($limit)
            )
            ->get()
            ->map(function ($row) {

                $model = new LeaderboardRow();

                foreach ($row as $key => $value) {

                    $model->$key = $value;
                }

                return $model;
            });

        $ranked = app(
            RankingService::class
        )->rank(
            collect($rows),
            'weekly_points',
            config('league.ranking_type')
        );

        $promoteCount = $group->league
            ->rule
            ->promote_count ?? 0;

        $demoteCount = $group->league
            ->rule
            ->demote_count ?? 0;

        $totalUsers = $ranked->count();
        $timeLeft = max(0, now()->diffInSeconds($periodEnd, false));

        $formatted = $ranked
            ->values()
            ->map(function (
                $row,
                $index
            ) use (
                $promoteCount,
                $demoteCount,
                $totalUsers
            ) {

                $position = $index + 1;

                $zone = 'safe';

                if (
                    $promoteCount > 0 &&
                    $row->computed_rank <= $promoteCount
                ) {

                    $zone = 'promotion';
                } elseif (
                    $demoteCount > 0 &&
                    $position > (
                        $totalUsers - $demoteCount
                    )
                ) {

                    $zone = 'demotion';
                }

                return [
                    'rank' => $row->computed_rank,
                    'user_id' => $row->user_id,
                    'name' => $row->name,

                    'avatar_url' => !empty($row->avatar)
                        ? app(
                            S3StorageService::class
                        )->presignedDownloadUrl(
                            $row->avatar,
                            config(
                                'app.aws_temp_url_expires'
                            )
                        )
                        : null,

                    'last_earned_points' => (int)
                    $row->last_earned_points,

                    'points' => (int)
                    $row->weekly_points,

                    'zone' => $zone,
                ];
            });

        $currentLeague = $group->league;

        $nextLeague = League::where('level', '>', $currentLeague->level)
            ->orderBy('level')
            ->first();
        if ($nextLeague) {
            $nextLeague->applyTranslations();
        }

        $prevLeague = League::where('level', '<', $currentLeague->level)
            ->orderByDesc('level')
            ->first();
        if ($prevLeague) {
            $prevLeague->applyTranslations();
        }

        $authUserLastPoints = null;

        $currentLeague = $group->league;

        $currentLeague->applyTranslations();

        $leagueIconUrl = !empty($currentLeague->icon)
            ? app(
                S3StorageService::class
            )->presignedDownloadUrl(
                $currentLeague->icon,
                config(
                    'app.aws_temp_url_expires'
                )
            )
            : null;

        return response()->json([
            'type' => 'running',

            'meta' => [

                'last_points_earned' => $authUserLastPoints !== null ? (int) $authUserLastPoints : null,
                'league_name'   => $currentLeague->name,
                'league_level'  => $currentLeague->level,
                'league_icon_url' => $leagueIconUrl,
                'week_start'    => $periodStart->toDateString(),
                'week_end'      => $periodEnd->toDateString(),
                'time_left_seconds' => $timeLeft, //timestamp

                'season_id' => $season->id,

                'season_name' => $season->name,

                'season_type' => $season->type,

                'season_status' => $season->status,

                'season_start' => $periodStart
                    ->toDateString(),

                'season_end' => $periodEnd
                    ->toDateString(),

                'time_left_in_seconds' => max(
                    0,
                    now()->diffInSeconds(
                        $periodEnd,
                        false
                    )
                ),

                'promote_count' => $promoteCount,

                'demote_count' => $demoteCount,
            ],

            'leaderboard' => $formatted,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | HISTORICAL LEADERBOARD
    |--------------------------------------------------------------------------
    */

    private function buildHistoricalLeaderboard(
        LeagueGroup $group,
        LeagueSeason $season,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?int $limit = null
    ) {

        $rows = UserLeagueHistory::query()
            ->with('user')
            ->where(
                'season_id',
                $season->id
            )
            ->where(
                'league_group_id',
                $group->id
            )
            ->orderBy('final_rank')
            ->when(
                $limit,
                fn($q) => $q->limit($limit)
            )
            ->get();

        if ($rows->isEmpty()) {

            return ApiResponse::error(
                'No leaderboard found',
                404
            );
        }

        $formatted = $rows->map(
            function ($row) {

                return [

                    'rank' => (int)
                    $row->final_rank,

                    'user_id' => $row->user->id,

                    'name' => $row->user->name,

                    'avatar_url' => !empty($row->user->avatar)
                        ? app(
                            S3StorageService::class
                        )->presignedDownloadUrl(
                            $row->user->avatar,
                            config(
                                'app.aws_temp_url_expires'
                            )
                        )
                        : null,

                    'points' => (int)
                    $row->weekly_points,

                    'zone' => match ($row->result) {
                        'promoted' => 'promotion',
                        'demoted' => 'demotion',
                        default => 'safe',
                    },
                ];
            }
        );

        return response()->json([

            'type' => 'historical',

            'meta' => [

                'season_id' => $season->id,

                'season_name' => $season->name,

                'season_type' => $season->type,

                'season_status' => $season->status,

                'season_start' => $periodStart
                    ->toDateString(),

                'season_end' => $periodEnd
                    ->toDateString(),
            ],

            'leaderboard' => $formatted,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | INJECT AUTH USER
    |--------------------------------------------------------------------------
    */

    private function injectAuthUser(
        JsonResponse $response,
        ?User $authUser
    ): JsonResponse {

        $data = $response->getData(true);

        $data['leaderboard'] = array_map(
            function ($row) use (
                $authUser
            ) {

                $row['is_me'] = $authUser
                    ? $authUser->id === $row['user_id']
                    : false;

                return $row;
            },
            $data['leaderboard'] ?? []
        );

        if ($authUser) {

            $data['meta']['last_points_earned'] =
                (int) DB::table('leaderboard')
                    ->where(
                        'user_id',
                        $authUser->id
                    )
                    ->orderByDesc(
                        'last_activity_time'
                    )
                    ->value(
                        'last_earned_points'
                    );
        }

        return response()->json(
            $data,
            $response->getStatusCode()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | PUBLIC LEADERBOARD
    |--------------------------------------------------------------------------
    */

    public function publicLeaderboard(
        $user = null
    ) {

        $leagues = League::query()
            ->whereIn(
                'level',
                [1, 2, 3]
            )
            ->orderBy('level')
            ->get()
            ->each
            ->applyTranslations();

        return response()->json([

            'type' => 'public_leagues',

            'is_guest' => $user
                ? $user->is_guest
                : true,

            'data' => $leagues->map(
                function ($league) {

                    return [

                        'id' => $league->id,

                        'name' => $league->name,

                        'level' => $league->level,

                        'icon_url' => !empty($league->icon)
                            ? app(
                                S3StorageService::class
                            )->presignedDownloadUrl(
                                $league->icon,
                                config(
                                    'app.aws_temp_url_expires'
                                )
                            )
                            : null,
                    ];
                }
            ),
        ]);
    }
}
