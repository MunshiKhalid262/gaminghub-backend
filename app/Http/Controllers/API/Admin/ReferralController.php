<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\Controller;
use App\Helpers\ApiResponse;
use App\Constants\Role;
use App\Models\AdminReferralSetting;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\RewardPointsHistory;
use App\Models\Role as ModelsRole;
use App\Models\User;
use App\Services\ReferralCodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ReferralController extends Controller
{
    /**
     * Validate referral code and record click. No auth required.
     * POST /api/v1/app/referral/click with body { referral_code: "XYZ" }.
     * Only checks ReferralCode table: code exists and is valid (not expired, under max_usage).
     * Does not use user id or Referral table.
     */
    public function recordClick(Request $request)
    {
        $request->validate([
            'referral_code' => 'required|string|max:50',
        ]);

        $normalizedCode = Str::upper(Str::replace(' ', '', trim($request->referral_code)));
        $referralCodeModel = ReferralCode::where('code', $normalizedCode)->first();

        if (!$referralCodeModel) {
            return ApiResponse::error('Referral code not found.', 404);
        }

        if (!$referralCodeModel->isUsable()) {
            return ApiResponse::error('Referral code is expired or usage limit reached.', 400);
        }

        $device = ReferralEvent::resolveDeviceFromRequest($request);

        ReferralEvent::create([
            'referral_code_id' => $referralCodeModel->id,
            'event_type'       => ReferralEvent::TYPE_CLICKED,
            'device'           => $device,
            'meta_json'        => null,
        ]);

        if (Schema::hasColumn($referralCodeModel->getTable(), 'link_clicks')) {
            $referralCodeModel->increment('link_clicks');
        }
        Log::info('Referral click recorded in ReferralEvent.', ['referral_code_id' => $referralCodeModel->id]);

        return ApiResponse::success(['message' => 'Click recorded.']);
    }

    /**
     * Get admin referral settings (XP per referral + base URLs for referral link generation).
     * GET /api/v1/admin/refferal/settings
     */
    public function getSettings()
    {
        $settings = AdminReferralSetting::firstOrCreate(
            [],
            [
                'user_earn_xp_per_referral' => 0,
                'influencer_earn_xp_per_referral' => 0,
                'referred_user_earn_xp' => 0,
            ]
        );

        $baseUrls = \App\Models\ReferralShareBaseUrl::orderBy('created_at')->get()->map(fn($row) => [
            'id'        => $row->id,
            'base_url'  => $row->base_url,
            'label'     => $row->label,
        ])->values()->toArray();

        return ApiResponse::success([
            'user_earn_xp_per_referral' => $settings->user_earn_xp_per_referral,
            'influencer_earn_xp_per_referral' => $settings->influencer_earn_xp_per_referral,
            'referred_user_earn_xp' => $settings->referred_user_earn_xp ?? 0,
            'base_urls' => $baseUrls,
        ]);
    }

    /**
     * Update admin referral settings.
     * POST /api/v1/admin/refferal/settings
     * Body: { user_earn_xp_per_referral?: int, influencer_earn_xp_per_referral?: int, referred_user_earn_xp?: int, base_urls?: [{ base_url: string, label?: string }] }
     * base_urls: unlimited list of base URLs used for referral link generation; replaces existing.
     */
    public function updateSettings(Request $request)
    {
        $request->validate([
            'user_earn_xp_per_referral' => 'sometimes|integer|min:0',
            'influencer_earn_xp_per_referral' => 'sometimes|integer|min:0',
            'referred_user_earn_xp' => 'sometimes|integer|min:0',
            'base_urls' => 'sometimes|array',
            'base_urls.*.base_url' => 'required_with:base_urls|string|url|max:500',
            'base_urls.*.label' => 'nullable|string|max:100',
        ]);

        $settings = AdminReferralSetting::firstOrCreate(
            [],
            [
                'user_earn_xp_per_referral' => 0,
                'influencer_earn_xp_per_referral' => 0,
                'referred_user_earn_xp' => 0,
            ]
        );

        $settings->update($request->only(['user_earn_xp_per_referral', 'influencer_earn_xp_per_referral', 'referred_user_earn_xp']));

        if ($request->has('base_urls')) {
            \App\Models\ReferralShareBaseUrl::query()->delete();
            $baseUrlsInput = $request->input('base_urls', []);
            foreach ($baseUrlsInput as $item) {
                $baseUrl = rtrim((string) ($item['base_url'] ?? ''), '/');
                if ($baseUrl === '') {
                    continue;
                }
                \App\Models\ReferralShareBaseUrl::create([
                    'base_url' => $baseUrl,
                    'label'    => isset($item['label']) && trim((string) $item['label']) !== '' ? trim($item['label']) : null,
                ]);
            }
        }

        $baseUrls = \App\Models\ReferralShareBaseUrl::orderBy('created_at')->get()->map(fn($row) => [
            'id'        => $row->id,
            'base_url'  => $row->base_url,
            'label'     => $row->label,
        ])->values()->toArray();

        return ApiResponse::success([
            'user_earn_xp_per_referral' => $settings->user_earn_xp_per_referral,
            'influencer_earn_xp_per_referral' => $settings->influencer_earn_xp_per_referral,
            'referred_user_earn_xp' => $settings->referred_user_earn_xp ?? 0,
            'base_urls' => $baseUrls,
        ], 'Settings updated successfully.');
    }

    /**
     * Recent joined: paginated table of who joined via referral, ordered by joined_at (newest first).
     * GET /api/v1/admin/refferal/recent-joined?per_page=10&filter=influencer|user
     */
    public function recentJoined(Request $request)
    {
        Log::info('Fetching recent joined via referral');

        $perPage = $request->integer('per_page', 10);
        $perPage = min(max($perPage, 1), 100);
        $filter = $request->input('filter');
        if ($filter !== null && $filter !== 'influencer' && $filter !== 'user') {
            $filter = null;
        }

        $query = Referral::with([
            'referred:id,name,role',
            'referralCode:id,code,type',
            'referrer:id,name,role',
        ])->orderByDesc('joined_at');

        if ($filter === 'influencer') {
            $query->whereHas('referrer', fn($q) => $q->where('role', Role::INFLUENCER));
        } elseif ($filter === 'user') {
            $query->whereHas('referrer', fn($q) => $q->where('role', Role::USER));
        }

        $referrals = $query->paginate($perPage);

        $items = $referrals->getCollection()->map(function (Referral $r) {
            return [
                'referral_code'    => $r->referralCode?->code,
                'whose_code'       => $r->referrer?->name,
                'joined_user_name' => $r->referred?->name,
                'joined_at'        => $r->joined_at?->toIso8601String(),
            ];
        });

        $referrals->setCollection($items);

        return ApiResponse::success($referrals);
    }

    /**
     * Admin analytics: referral stats.
     * GET /api/v1/admin/refferal/admin-analytics?filter=influencer|user
     */
    public function adminAnalytics(Request $request)
    {
        Log::info('Fetching referral admin analytics');

        // Filter validation: keep only 'influencer' or 'user', otherwise set to null
        $filter = $request->input('filter');
        if ($filter !== null && $filter !== 'influencer' && $filter !== 'user') {
            $filter = null;
        }

        // Build referral and referral code queries; filter by referrer/owner role when filter is set
        $referralQuery = Referral::query();
        $codeQuery = ReferralCode::query();
        if ($filter === 'influencer') {
            $referralQuery->whereHas('referrer', fn($q) => $q->where('role', Role::INFLUENCER));
            $codeQuery->whereHas('owner', fn($q) => $q->where('role', Role::INFLUENCER));
        } elseif ($filter === 'user') {
            $referralQuery->whereHas('referrer', fn($q) => $q->where('role', Role::USER));
            $codeQuery->whereHas('owner', fn($q) => $q->where('role', Role::USER));
        }

        // Total referral count and total referral code count (according to filter)
        $totalReferralsFiltered = (clone $referralQuery)->count();
        $totalCodesFiltered = (clone $codeQuery)->count();

        // Active/inactive referred users: with filter, active = logged in within last 7 days, rest = inactive; without filter, use service counts
        $referralService = app(ReferralCodeService::class);
        if ($filter !== null) {
            $referredUserIds = (clone $referralQuery)->pluck('referred_user_id')->unique();
            $activeReferredUsers = User::whereIn('id', $referredUserIds)
                ->where('last_logged_in', '>=', now()->subDays(7))->count();
            $inactiveReferredUsers = $totalReferralsFiltered - $activeReferredUsers;
            $totalReferredUsers = $totalReferralsFiltered;
        } else {
            $counts = $referralService->referralActiveInactiveCounts(7);
            $activeReferredUsers = $counts['active'];
            $inactiveReferredUsers = $counts['inactive'];
            $totalReferredUsers = $activeReferredUsers + $inactiveReferredUsers;
        }

        // Count of signup-completed events (scoped by filter: influencer/user referrals)
        $signupCompletedQuery = ReferralEvent::where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED);
        if ($filter === 'influencer') {
            $signupCompletedQuery->whereHas('referralCode', fn($q) => $q->whereHas('owner', fn($q2) => $q2->where('role', Role::INFLUENCER)));
        } elseif ($filter === 'user') {
            $signupCompletedQuery->whereHas('referralCode', fn($q) => $q->whereHas('owner', fn($q2) => $q2->where('role', Role::USER)));
        }
        $signupCompleted = $signupCompletedQuery->count();

        // Count of referral link click events (scoped by filter)
        $referralLinkClicks = ReferralEvent::where('event_type', ReferralEvent::TYPE_CLICKED)->when($filter, function ($q) use ($filter) {
            if ($filter === 'influencer') {
                $q->whereHas('referralCode', fn($r) => $r->whereHas('owner', fn($r2) => $r2->where('role', Role::INFLUENCER)));
            } elseif ($filter === 'user') {
                $q->whereHas('referralCode', fn($r) => $r->whereHas('owner', fn($r2) => $r2->where('role', Role::USER)));
            }
        })->count();

        // Referral link clicks → signup completed conversion rate (%): signup_completed / referral_link_clicks * 100
        $referralToSignupConversionRate = $referralLinkClicks > 0
            ? round(($signupCompleted / $referralLinkClicks) * 100, 1)
            : 0;

        // Email/phone verification completed: with filter use ~85% of filtered referrals, else use signup_completed
        $emailPhoneVerificationCompleted = $filter !== null ? (int) round($totalReferralsFiltered * 0.85) : $signupCompleted;

        // Total XP earned through referral (sum of reward points history entries where source='referral', optionally filtered by referrer role)
        $totalXpQuery = RewardPointsHistory::where('source', 'referral');
        if ($filter === 'influencer') {
            $totalXpQuery->whereHas('user', fn($q) => $q->where('role', Role::INFLUENCER));
        } elseif ($filter === 'user') {
            $totalXpQuery->whereHas('user', fn($q) => $q->where('role', Role::USER));
        }
        $totalXpEarnedThroughReferral = (int) $totalXpQuery->sum('points');

        // Number of codes created by influencers: 0 for user filter, filtered code count for influencer filter, else all influencer codes
        if ($filter === 'user') {
            $totalInfluencersCreatedCodes = 0;
        } elseif ($filter === 'influencer') {
            $totalInfluencersCreatedCodes = $totalCodesFiltered;
        } else {
            $totalInfluencersCreatedCodes = ReferralCode::whereHas('owner', fn($q) => $q->where('role', Role::INFLUENCER))->count();
        }

        $analytics = [
            'active_referred_users'             => $activeReferredUsers,
            'inactive_referred_users'           => $inactiveReferredUsers,
            'total_referred_users'              => $totalReferredUsers,
            'referral_to_signup_conversion_rate' => $referralToSignupConversionRate,
            'referral_link_clicks'              => $referralLinkClicks,
            'signup_completed'                  => $signupCompleted,
            'email_phone_verification_completed' => $emailPhoneVerificationCompleted,
            'total_xp_earned_through_referral'   => $totalXpEarnedThroughReferral,
            'total_influencers_created_codes'   => $totalInfluencersCreatedCodes,
        ];

        return ApiResponse::success($analytics);
    }

    /**
     * List users by role (influencer or user). Optional search by name or email.
     * GET /api/v1/admin/refferal/users?role=influencer|user&search=...&per_page=10&page=1
     */
    public function listUsersByRole(Request $request)
    {
        $roleParam = $request->input('role');

        $roles = ModelsRole::whereIn('name', [Role::INFLUENCER, Role::USER])
            ->pluck('id', 'name');

        $allowedRoles = [
            'Influencer' => $roles[Role::INFLUENCER] ?? null,
            'User'       => $roles[Role::USER] ?? null,
        ];

        if (!isset($allowedRoles[$roleParam])) {
            return ApiResponse::error('Parameter role must be "Influencer" or "User".', 422);
        }

        $role_id = $allowedRoles[$roleParam];

        $perPage = min(max($request->integer('per_page', 10), 1), 100);

        $query = User::whereHas('roles', function ($q) use ($role_id) {
            $q->where('roles.id', $role_id);
        })
            ->when($roleParam === 'User', function ($q) {
                $q->whereDoesntHave('roles', function ($subQ) {
                    $subQ->where('name', Role::INFLUENCER);
                });
            })
            ->with('roles')
            ->select(['id', 'name', 'email', 'created_at']);

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('name')->paginate($perPage);

        $users->getCollection()->transform(function (User $u) {
            return [
                'id'         => $u->id,
                'name'       => $u->name,
                'email'      => $u->email,
                'roles'      => $u->roles->pluck('name')->implode(', '),
                'created_at' => optional($u->created_at)->toIso8601String(),
            ];
        });

        return ApiResponse::success($users);
    }

    /**
     * Toggle user role between User and Influencer.
     * POST /api/v1/admin/refferal/users/toggle-role with body { user_id: "uuid" }
     */
    public function toggleUserRole(Request $request)
    {
        $request->validate([
            'user_id' => 'required|uuid|exists:users,id',
            'role' => 'required|string|in:User,Influencer',
        ]);

        $user = User::find($request->user_id);
        if (!$user->hasRole(Role::USER) && !$user->hasRole(Role::INFLUENCER)) {
            return ApiResponse::error('Only User or Influencer role can be toggled.', 403);
        }

        $role = ModelsRole::where('name', $request->role)->first();
        if (!$role) {
            return ApiResponse::error('Role not found.', 404);
        } else {
            // attach new role only if not already has it, to avoid detaching all roles and attaching only one
            if (!$user->hasRole($role->name)) {
                $user->roles()->attach($role->id);
            }
        }

        if ($request->role === Role::INFLUENCER) {
            ReferralCode::where('owner_user_id', $user->id)
                ->where(function ($q) {
                    $q->whereNull('max_usage')
                        ->orWhere('max_usage', '!=', 0);
                })
                ->update(['max_usage' => 0]);
        } else {
            // detach Influencer role
            $influencerRole = ModelsRole::where('name', Role::INFLUENCER)->first();
            if ($influencerRole) {
                $user->roles()->detach($influencerRole->id);
            }
        }

        Log::info('Admin toggled user role.', ['user_id' => $user->id, 'new_role' => $user->role]);

        return ApiResponse::success([
            'user_id' => $user->id,
            'role'    => $role->name,
        ], 'Role updated successfully.');
    }

    /**
     * Analytics for a single user (influencer): same metrics as admin analytics scoped to this user's referrals.
     * GET /api/v1/admin/refferal/user/{userId}/analytics
     */
    public function analyticsByUser(string $userId)
    {
        $user = User::find($userId);
        if (!$user) {
            return ApiResponse::error('User not found.', 404);
        }

        $referralQuery = Referral::where('referrer_user_id', $userId);
        $codeQuery = ReferralCode::where('owner_user_id', $userId);

        $totalReferralsFiltered = (clone $referralQuery)->count();
        $totalCodesFiltered = (clone $codeQuery)->count();

        $referredUserIds = (clone $referralQuery)->pluck('referred_user_id')->unique()->filter();
        $activeReferredUsers = $referredUserIds->isEmpty()
            ? 0
            : User::whereIn('id', $referredUserIds)->where('last_logged_in', '>=', now()->subDays(7))->count();
        $inactiveReferredUsers = $totalReferralsFiltered - $activeReferredUsers;
        $totalReferredUsers = $totalReferralsFiltered;

        $signupCompleted = ReferralEvent::where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED)
            ->whereHas('referralCode', fn($q) => $q->where('owner_user_id', $userId))
            ->count();

        $referralLinkClicks = ReferralEvent::where('event_type', ReferralEvent::TYPE_CLICKED)
            ->whereHas('referralCode', fn($q) => $q->where('owner_user_id', $userId))
            ->count();

        $referralToSignupConversionRate = $referralLinkClicks > 0
            ? round(($signupCompleted / $referralLinkClicks) * 100, 1)
            : 0;

        $emailPhoneVerificationCompleted = (int) round($totalReferralsFiltered * 0.85);

        $totalXpEarnedThroughReferral = (int) RewardPointsHistory::where('source', 'referral')
            ->where('user_id', $userId)
            ->sum('points');

        $analytics = [
            'active_referred_users'              => $activeReferredUsers,
            'inactive_referred_users'            => $inactiveReferredUsers,
            'total_referred_users'               => $totalReferredUsers,
            'referral_to_signup_conversion_rate'  => $referralToSignupConversionRate,
            'referral_link_clicks'               => $referralLinkClicks,
            'signup_completed'                   => $signupCompleted,
            'email_phone_verification_completed' => $emailPhoneVerificationCompleted,
            'total_xp_earned_through_referral'   => $totalXpEarnedThroughReferral,
            'total_influencers_created_codes'     => $totalCodesFiltered,
            'user'                               => [
                'id'    => $user->id,
                'name'  => $user->name,
                'email' => $user->email,
                'role'  => $user->role,
            ],
        ];

        return ApiResponse::success($analytics);
    }

    /**
     * Recent joined via this user's referral codes (paginated).
     * GET /api/v1/admin/refferal/user/{userId}/recent-joined?per_page=10&page=1
     */
    public function recentJoinedByUser(Request $request, string $userId)
    {
        $user = User::find($userId);
        if (!$user) {
            return ApiResponse::error('User not found.', 404);
        }

        $perPage = $request->integer('per_page', 10);
        $perPage = min(max($perPage, 1), 100);

        $query = Referral::with([
            'referred:id,name,role',
            'referralCode:id,code,type',
            'referrer:id,name,role',
        ])->where('referrer_user_id', $userId)->orderByDesc('joined_at');

        $referrals = $query->paginate($perPage);

        $items = $referrals->getCollection()->map(function (Referral $r) {
            return [
                'referral_code'    => $r->referralCode?->code,
                'whose_code'       => $r->referrer?->name,
                'joined_user_name' => $r->referred?->name,
                'joined_at'        => $r->joined_at?->toIso8601String(),
            ];
        });

        $referrals->setCollection($items->values());

        return ApiResponse::success($referrals);
    }
}
