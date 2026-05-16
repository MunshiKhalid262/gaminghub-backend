<?php

namespace App\Http\Controllers\API;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\ReferralEvent;
use App\Models\User;
use App\Services\ReferralCodeService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InfluencerController extends Controller
{
    /**
     * Influencer analytics (partially dynamic).
     * GET /api/v1/influencer/analytics
     */
    public function analytics(Request $request)
    {
        $user = auth('sanctum')->user();



        $referralLinkClicks = 0;
        $signupCompleted = 0;
        $signupCompletedByDevice = [
            'unknown' => 0, 'web' => 0, 'android' => 0, 'ios' => 0,
        ];
        $totalReferredUsers = 0;
        if ($user) {
            $referralLinkClicks = ReferralEvent::where('event_type', ReferralEvent::TYPE_CLICKED)
                ->whereHas('referralCode', function ($q) use ($user) {
                    $q->where('owner_user_id', $user->id);
                })
                ->count();

            $signupCompleted = ReferralEvent::where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED)
                ->whereHas('referralCode', function ($q) use ($user) {
                    $q->where('owner_user_id', $user->id);
                })
                ->count();

            // Signup completed counts by device (for bar chart)
            $signupByDeviceRaw = ReferralEvent::where('event_type', ReferralEvent::TYPE_SIGNUP_COMPLETED)
                ->whereHas('referralCode', function ($q) use ($user) {
                    $q->where('owner_user_id', $user->id);
                })
                ->selectRaw('device, COUNT(*) as count')
                ->groupBy('device')
                ->pluck('count', 'device')
                ->all();
            $signupCompletedByDevice = [
                'unknown'  => (int) ($signupByDeviceRaw[ReferralEvent::DEVICE_UNKNOWN] ?? 0),
                'web'     => (int) ($signupByDeviceRaw[ReferralEvent::DEVICE_WEB] ?? 0),
                'android' => (int) ($signupByDeviceRaw[ReferralEvent::DEVICE_ANDROID] ?? 0),
                'ios'     => (int) ($signupByDeviceRaw[ReferralEvent::DEVICE_IOS] ?? 0),
            ];

            $totalReferredUsers = (int) Referral::where('referrer_user_id', $user->id)
                ->selectRaw('COUNT(DISTINCT referred_user_id) as cnt')
                ->value('cnt');
        }

        // Referral link clicks → signup completed conversion rate (%) for this user
        $conversionRate = $referralLinkClicks > 0
            ? round(($signupCompleted / $referralLinkClicks) * 100, 1)
            : 0;

        // Users who joined via this influencer's referral code (referred_user_id list)
        $referredUserIds = $user
            ? Referral::where('referrer_user_id', $user->id)
            ->whereNotNull('referred_user_id')
            ->pluck('referred_user_id')
            ->unique()
            ->values()
            ->all()
            : [];

        // Active referred: referred users who logged in at least once in last 7 days (last_logged_in)
        $activeReferred = empty($referredUserIds)
            ? 0
            : (int) User::whereIn('id', $referredUserIds)
                ->where('last_logged_in', '>=', now()->subDays(7))
                ->count();

        $stats = [
            'referral_link_clicks'       => $referralLinkClicks,
            'signup_completed'           => $signupCompleted,
            'signup_completed_by_device'  => $signupCompletedByDevice,
            'total_referred_users'       => $totalReferredUsers,
            'conversion_rate'             => $conversionRate,
            'active_referred'             => $activeReferred,
        ];

        return ApiResponse::success($stats, 'Influencer analytics (static demo data).');
    }

    /**
     * List all base URLs (admin-configured) for building referral links.
     * GET /api/v1/influencer/referral-share-base-urls
     */
    public function indexReferralShareBaseUrls()
    {
        $items = \App\Models\ReferralShareBaseUrl::orderBy('created_at')->get()->map(fn($row) => [
            'id'       => $row->id,
            'base_url' => $row->base_url,
            'label'    => $row->label,
        ])->values()->toArray();
        return ApiResponse::success($items, 'Base URLs for referral links.');
    }

    /**
     * Validate referral code availability (for custom code input).
     * GET /api/v1/influencer/referral-code/validate?code=XYZ
     */
    public function validateReferralCode(Request $request)
    {
        $code = $request->input('code', '');
        $normalized = Str::upper(Str::replace(' ', '', trim((string) $code)));
        if ($normalized === '') {
            return ApiResponse::success(['available' => false, 'message' => 'Enter a code.'], 'Validation result.');
        }
        if (strlen($normalized) > 50) {
            return ApiResponse::success(['available' => false, 'message' => 'Code is too long.'], 'Validation result.');
        }
        $user = auth('sanctum')->user();
        $existing = ReferralCode::where('code', $normalized)->first();
        if (!$existing) {
            return ApiResponse::success(['available' => true, 'message' => 'Available.'], 'Validation result.');
        }
        if ($existing->owner_user_id === $user->id) {
            return ApiResponse::success(['available' => true, 'message' => 'Your current code.'], 'Validation result.');
        }
        return ApiResponse::success(['available' => false, 'message' => 'Already taken by someone else.'], 'Validation result.');
    }

    /**
     * Generate a new 8-character referral code (suggestion for regenerate).
     * POST /api/v1/influencer/referral-code/regenerate
     */
    public function regenerateReferralCode(Request $request)
    {
        $service = app(ReferralCodeService::class);
        $code = $service->suggestUniqueCode();
        return ApiResponse::success(['code' => $code], 'New code generated.');
    }

    /**
     * Update influencer's referral code.
     * POST /api/v1/influencer/referral-code/update with body { "code": "NEWCODE" }
     */
    public function updateReferralCode(Request $request)
    {
        $request->validate(['code' => 'required|string|max:50']);
        $user = auth('sanctum')->user();
        $newCode = Str::upper(Str::replace(' ', '', trim($request->input('code'))));
        if ($newCode === '') {
            return ApiResponse::error('Code cannot be empty.', 422);
        }
        $existing = ReferralCode::where('owner_user_id', $user->id)->first();
        if (!$existing) {
            return ApiResponse::error('No referral code found for your account.', 404);
        }
        $service = app(ReferralCodeService::class);
        try {
            $service->generate(
                $user->id,
                'influencer',
                $newCode,
                $existing->max_usage,
                $existing->expires_at
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
        return ApiResponse::success(
            ['code' => $newCode],
            'Referral code updated successfully.'
        );
    }

    /**
     * List users who joined via this influencer's referral code.
     * GET /api/v1/influencer/people?search=...&page=1&per_page=15
     * search: optional, filters by referred user's name or email (partial match).
     */
    public function people(Request $request)
    {
        $user = auth('sanctum')->user();
        $search = $request->input('search', '');
        $search = is_string($search) ? trim($search) : '';
        $perPage = min((int) $request->input('per_page', 15), 100);
        $perPage = $perPage > 0 ? $perPage : 15;

        $query = Referral::where('referrer_user_id', $user->id)
            ->whereNotNull('referred_user_id')
            ->with('referred');

        if ($search !== '') {
            $term = '%' . $search . '%';
            $query->whereHas('referred', function ($q) use ($term) {
                $q->where('name', 'like', $term)->orWhere('email', 'like', $term);
            });
        }

        $paginated = $query->orderByDesc('joined_at')->paginate($perPage);

        $items = $paginated->getCollection()->map(function (Referral $referral) {
            $referredUser = $referral->referred;
            return [
                'user_id'   => $referredUser?->id,
                'name'      => $referredUser?->name,
                'email'     => $referredUser?->email,
                'joined_at' => $referral->joined_at?->format('c'),
            ];
        })->values()->all();

        return ApiResponse::success([
            'data'         => $items,
            'current_page' => $paginated->currentPage(),
            'last_page'    => $paginated->lastPage(),
            'per_page'     => $paginated->perPage(),
            'total'        => $paginated->total(),
        ], 'People who joined with your referral code.');
    }
}
