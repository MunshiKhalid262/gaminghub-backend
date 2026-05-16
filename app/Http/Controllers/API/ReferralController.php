<?php

namespace App\Http\Controllers\API;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\RewardPointsHistory;
use App\Services\ReferralCodeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReferralController extends Controller
{
    /**
     * Get or create the authenticated user's referral code and return code.
     */
    private function getAuthUserReferralCode(Request $request): string
    {
        $user = $request->user('sanctum');
        $referralCode = ReferralCode::where('owner_user_id', $user->id)->first();

        if (!$referralCode) {
            $referralCode = app(ReferralCodeService::class)->generate($user->id, 'user', null, 0, null);
        }

        return $referralCode->code;
    }

    /**
     * Return referral code IDs for the given user (owner).
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function getReferralCodeIdsForUser(string $userId): \Illuminate\Support\Collection
    {
        return ReferralCode::where('owner_user_id', $userId)->pluck('id');
    }

    /**
     * Compute the 4 stats + optional 6-month performance for a user (by their referral codes).
     *
     * @return array{total_referrals: int, points_earned: int, total_link_clicks: int, signup_completed: int, conversion_rate: string, performance?: array}
     */
    private function computeStatsForUser(string $userId, bool $includePerformance = false): array
    {
        $codeIds = $this->getReferralCodeIdsForUser($userId);

        $totalReferrals = Referral::where('referrer_user_id', $userId)->count();
        $pointsEarned = (int) RewardPointsHistory::where('user_id', $userId)->where('source', 'referral')->sum('points');

        $baseQuery = ReferralEvent::whereIn('referral_code_id', $codeIds);
        $totalLinkClicks = (clone $baseQuery)->where('event_type', ReferralEvent::TYPE_CLICKED)->count();
        $signupCompleted = (clone $baseQuery)->where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED)->count();

        $conversionRate = $totalLinkClicks > 0
            ? round(($signupCompleted / $totalLinkClicks) * 100, 1) . '%'
            : '0%';

        $result = [
            'total_referrals'     => $totalReferrals,
            'points_earned'       => $pointsEarned,
            'total_link_clicks'   => $totalLinkClicks,
            'conversion_rate'     => $conversionRate,
        ];

        if ($includePerformance && $codeIds->isNotEmpty()) {
            $performance = [];
            for ($i = 5; $i >= 0; $i--) {
                $date = Carbon::now()->subMonths($i);
                $start = $date->copy()->startOfMonth();
                $end = $date->copy()->endOfMonth();
                $clicks = ReferralEvent::whereIn('referral_code_id', $codeIds)
                    ->where('event_type', ReferralEvent::TYPE_CLICKED)
                    ->whereBetween('created_at', [$start, $end])
                    ->count();
                $signups = ReferralEvent::whereIn('referral_code_id', $codeIds)
                    ->where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED)
                    ->whereBetween('created_at', [$start, $end])
                    ->count();
                $performance[] = [
                    'month'   => $date->format('M'),
                    'clicks'  => $clicks,
                    'signups' => $signups,
                ];
            }
            $result['performance'] = $performance;
        }

        return $result;
    }

    /**
     * GET /api/v1/app/referral/stats-influencer
     * Real stats: total referrals, points earned, conversion rate, total link clicks; + performance (last 6 months). No referral_base_url or pending_points.
     */
    public function getStatsInfluencer(Request $request)
    {
        $user = $request->user('sanctum');
        $code = $this->getAuthUserReferralCode($request);
        $stats = $this->computeStatsForUser($user->id, true);

        $data = [
            'creator_code'        => $code,
            'points_per_referral' => 500,
            'dashboard_url'       => 'https://rov.gg/creator-dashboard',
            'stats'               => [
                'total_referrals'   => $stats['total_referrals'],
                'points_earned'     => $stats['points_earned'],
                'total_link_clicks' => $stats['total_link_clicks'],
                'conversion_rate'   => $stats['conversion_rate'],
            ],
            'performance'         => $stats['performance'] ?? [],
        ];

        return ApiResponse::success($data);
    }

    /**
     * GET /api/v1/app/referral/history-influencer?page=1
     * Paginated referral history: Name, Email, Joined from referrals (referred user). 5 per page.
     */
    public function getHistoryInfluencer(Request $request)
    {
        $user = $request->user('sanctum');
        $perPage = 5;
        $paginator = Referral::where('referrer_user_id', $user->id)
            ->with('referred:id,name,email')
            ->orderByDesc('joined_at')
            ->paginate($perPage);

        $rows = $paginator->getCollection()->map(function (Referral $r) {
            return [
                'name'  => $r->referred?->name ?? '—',
                'email' => $r->referred?->email ?? '—',
                'joined' => $r->joined_at?->format('Y-m-d') ?? '—',
            ];
        })->values()->all();

        return ApiResponse::success([
            'rows'       => $rows,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /**
     * GET /api/v1/app/referral/stats-user
     * Real stats: total referrals, points earned, conversion rate, total link clicks. No referral_base_url or pending_points.
     */
    public function getStatsUser(Request $request)
    {
        $user = $request->user('sanctum');
        $code = $this->getAuthUserReferralCode($request);
        $stats = $this->computeStatsForUser($user->id, false);

        $data = [
            'referral_code'       => $code,
            'points_per_referral' => 200,
            'stats'               => [
                'total_referrals'   => $stats['total_referrals'],
                'points_earned'     => $stats['points_earned'],
                'total_link_clicks' => $stats['total_link_clicks'],
                'conversion_rate'   => $stats['conversion_rate'],
            ],
        ];

        return ApiResponse::success($data);
    }

    /**
     * GET /api/v1/app/referral/history-user?page=1
     * Paginated referral history: Name, Email, Joined from referrals (referred user). 5 per page.
     */
    public function getHistoryUser(Request $request)
    {
        $user = $request->user('sanctum');
        $perPage = 5;
        $paginator = Referral::where('referrer_user_id', $user->id)
            ->with('referred:id,name,email')
            ->orderByDesc('joined_at')
            ->paginate($perPage);

        $rows = $paginator->getCollection()->map(function (Referral $r) {
            return [
                'name'  => $r->referred?->name ?? '—',
                'email' => $r->referred?->email ?? '—',
                'joined' => $r->joined_at?->format('Y-m-d') ?? '—',
            ];
        })->values()->all();

        return ApiResponse::success([
            'rows'       => $rows,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /**
     * GET /api/v1/app/referral/influencer-code-modify
     * Returns the authenticated influencer's current referral code. Restricted to role Influencer.
     */
    public function getInfluencerCodeModify(Request $request)
    {
        $user = $request->user('sanctum');
        $user->loadMissing('roles');
        if (!$user->hasRole(Role::INFLUENCER)) {
            return ApiResponse::error('Only influencers can access this endpoint.', 403);
        }

        $referralCode = ReferralCode::where('owner_user_id', $user->id)->first();
        if (!$referralCode) {
            $referralCode = app(ReferralCodeService::class)->generate($user->id, 'influencer', null, 0, null);
        }

        return ApiResponse::success(['code' => $referralCode->code]);
    }

    /**
     * POST /api/v1/app/referral/influencer-code-modify
     * Body: { "code": "NEW_CODE" }. Updates the authenticated influencer's referral code. Restricted to role Influencer.
     */
    public function postInfluencerCodeModify(Request $request)
    {
        $user = $request->user('sanctum');
        $user->loadMissing('roles');
        if (!$user->hasRole(Role::INFLUENCER)) {
            return ApiResponse::error('Only influencers can access this endpoint.', 403);
        }

        $request->validate([
            'code' => 'required|string|max:50|regex:/^[A-Za-z0-9_-]+$/',
        ]);

        $newCode = Str::upper(Str::replace(' ', '', trim($request->input('code'))));
        if ($newCode === '') {
            return ApiResponse::error('Invalid code.', 422);
        }

        try {
            $referralCode = app(ReferralCodeService::class)->generate($user->id, 'influencer', $newCode, 0, null);
            return ApiResponse::success(['code' => $referralCode->code], 'Referral code updated.');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /**
     * GET /api/v1/app/referral/influencer-code-validate?code=XXX
     * Checks if the given code is available (not taken by another user). For debounce/typing.
     * Returns { "available": true } if code can be used (free or current user's), { "available": false } if taken.
     */
    public function getInfluencerCodeValidate(Request $request)
    {
        $user = $request->user('sanctum');
        $user->loadMissing('roles');
        if (!$user->hasRole(Role::INFLUENCER)) {
            return ApiResponse::error('Only influencers can access this endpoint.', 403);
        }

        $code = Str::upper(Str::replace(' ', '', trim($request->input('code', ''))));
        if ($code === '') {
            return ApiResponse::success(['available' => false, 'reason' => 'empty']);
        }

        $existing = ReferralCode::where('code', $code)->first();
        if (!$existing) {
            return ApiResponse::success(['available' => true]);
        }
        if ($existing->owner_user_id === $user->id) {
            return ApiResponse::success(['available' => true]);
        }
        return ApiResponse::success(['available' => false, 'reason' => 'taken']);
    }
}
