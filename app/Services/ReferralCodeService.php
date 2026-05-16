<?php

namespace App\Services;

use App\Constants\Role;
use App\Helpers\DbHelper;
use App\Models\AdminReferralSetting;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReferralCodeService
{
    protected int $codeLength = 8;

    /**
     * Generate a referral code: auto-generated (random) or custom, based on type.
     * If this owner already has a code for this type, that record is updated (rewritten); otherwise a new one is created.
     *
     * @param string $ownerUserId User ID who owns the code
     * @param string $type 'user' | 'influencer'
     * @param string|null $customCode If provided, this code is used (must be unique). Otherwise auto-generated.
     * @param int|null $maxUsage Max uses; 0 or null = unlimited
     * @param \DateTimeInterface|null $expiresAt Optional expiry
     * @return ReferralCode
     * @throws \InvalidArgumentException If type invalid or custom code already exists (for another record)
     * @throws \RuntimeException If unique auto code could not be generated
     */
    public function generate(
        string $ownerUserId,
        string $type,
        ?string $customCode = null,
        ?int $maxUsage = null,
        ?\DateTimeInterface $expiresAt = null
    ): ReferralCode {
        $this->validateType($type);

        $existing = ReferralCode::where('owner_user_id', $ownerUserId)->first();

        if ($customCode !== null && trim($customCode) !== '') {
            $code = Str::upper(Str::replace(' ', '', trim($customCode)));
            $codeExists = ReferralCode::where('code', $code)->when($existing, fn($q) => $q->where('id', '!=', $existing->id))->exists();
            if ($codeExists) {
                throw new \InvalidArgumentException('Referral code already exists: ' . $code);
            }
        } else {
            $code = $this->generateUniqueCode();
        }

        if ($existing) {
            $existing->update([
                'code'       => $code,
                'max_usage' => $maxUsage,
                'expires_at' => $expiresAt,
            ]);
            $referralCode = $existing->fresh();
            Log::info('Referral code rewritten for owner+type', [
                'code_id'       => $referralCode->id,
                'owner_user_id' => $ownerUserId,
                'type'          => $type,
            ]);
            return $referralCode;
        }

        $referralCode = ReferralCode::create([
            'code'          => $code,
            'owner_user_id' => $ownerUserId,
            'type'          => $type,
            'max_usage'     => $maxUsage,
            'used_count'    => 0,
            'expires_at'    => $expiresAt,
        ]);

        Log::info('Referral code generated', [
            'code_id'       => $referralCode->id,
            'owner_user_id' => $ownerUserId,
            'type'          => $type,
        ]);

        return $referralCode;
    }

    /**
     * Apply a referral code (validates, increments used_count).
     *
     * @param string $code Referral code string
     * @return bool True if applied, false otherwise
     */
    public function applyCode(string $code): bool
    {
        $referralCode = $this->findByCode($code);
        if (!$referralCode) {
            Log::info('Referral code not found', ['code' => $code]);
            return false;
        }
        if (!$referralCode->isUsable()) {
            Log::info('Referral code not usable (expired or max_usage reached)', [
                'code' => $code,
                'referral_code_id' => $referralCode->id,
            ]);
            return false;
        }
        if (!$referralCode->incrementUsedCount()) {
            return false;
        }
        Log::info('Referral code applied', [
            'code' => $code,
            'referral_code_id' => $referralCode->id,
        ]);
        return true;
    }

    /**
     * Apply a referral code for a specific user (e.g. on register). Creates a Referral record and atomically increments code usage.
     * Uses DB-level check so max_usage is enforced even under concurrency.
     *
     * @param string $code Referral code string
     * @param string $referredUserId The user who used the code (e.g. newly registered)
     * @param bool $isOtpVerified Whether the referred user has verified email/OTP
     * @return array{ applied: bool, referral: Referral|null, reason: string } applied, referral (if applied), and reason for frontend/API
     */
    public function applyCodeForUser(string $code, string $referredUserId, bool $isOtpVerified = false): array
    {
        $code = Str::upper(Str::replace(' ', '', trim($code)));
        if ($code === '') {
            return ['applied' => false, 'referral' => null, 'reason' => 'invalid'];
        }

        if (Referral::where('referred_user_id', $referredUserId)->exists()) {
            Log::info('Referral already exists for user', ['referred_user_id' => $referredUserId]);
            return ['applied' => false, 'referral' => null, 'reason' => 'already_referred'];
        }

        $referralCode = $this->findByCode($code);
        if (!$referralCode) {
            Log::info('Referral code not found', ['code' => $code]);
            return ['applied' => false, 'referral' => null, 'reason' => 'not_found'];
        }

        if ($referralCode->owner_user_id === $referredUserId) {
            Log::info('Self-referral not allowed', ['user_id' => $referredUserId]);
            return ['applied' => false, 'referral' => null, 'reason' => 'self_referral'];
        }

        // Atomic increment: only increments if not expired and under max_usage (prevents race)
        if (!$referralCode->incrementUsedCountIfUnderLimit()) {
            Log::info('Referral code not usable or max_usage reached', ['code' => $code]);
            return ['applied' => false, 'referral' => null, 'reason' => 'expired_or_limit_reached'];
        }

        $referral = Referral::create([
            'id'                => (string) Str::uuid(),
            'referral_code_id'  => $referralCode->id,
            'referrer_user_id'  => $referralCode->owner_user_id,
            'referred_user_id'  => $referredUserId,
            'joined_at'         => now(),
            'is_otp_verified'   => $isOtpVerified,
        ]);

        Log::info('Referral code applied for user', [
            'code' => $code,
            'referred_user_id' => $referredUserId,
        ]);

        return ['applied' => true, 'referral' => $referral, 'reason' => 'applied'];
    }

    /**
     * Find a referral code by code string (normalized).
     */
    protected function findByCode(string $code): ?ReferralCode
    {
        $code = Str::upper(Str::replace(' ', '', trim($code)));
        return $code === '' ? null : ReferralCode::where('code', $code)->first();
    }

    protected function generateUniqueCode(): string
    {
        $maxAttempts = 50;
        for ($i = 0; $i < $maxAttempts; $i++) {
            $code = Str::upper(Str::random($this->codeLength));
            if (!ReferralCode::where('code', $code)->exists()) {
                return $code;
            }
        }
        throw new \RuntimeException('Could not generate unique referral code after ' . $maxAttempts . ' attempts.');
    }

    /**
     * Suggest a new unique referral code (e.g. for regenerate). 8 characters, alphanumeric.
     */
    public function suggestUniqueCode(): string
    {
        return $this->generateUniqueCode();
    }

    protected function validateType(string $type): void
    {
        $allowed = ['user', 'influencer'];
        if (!in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException('Referral code type must be one of: ' . implode(', ', $allowed));
        }
    }

    /**
     * Analytics: active and inactive referred users (all must have joined via referral code).
     * Active = referred users who logged in within the last 7 days (last_logged_in >= now - 7 days).
     * Inactive = referred users who have not logged in within the last 7 days (last_logged_in null or < now - 7 days).
     *
     * @param int $activeWithinDays Number of days to consider as "active" (default 7)
     * @return array{ active: int, inactive: int }
     */
    public function referralActiveInactiveCounts(int $activeWithinDays = 7): array
    {
        $referredUserIds = Referral::query()->distinct()->pluck('referred_user_id');
        if ($referredUserIds->isEmpty()) {
            return ['active' => 0, 'inactive' => 0];
        }

        $cutoff = now()->subDays($activeWithinDays);

        $active = User::whereIn('id', $referredUserIds)
            ->where('last_logged_in', '>=', $cutoff)
            ->count();

        $inactive = User::whereIn('id', $referredUserIds)
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('last_logged_in')
                    ->orWhere('last_logged_in', '<', $cutoff);
            })
            ->count();

        return [
            'active' => $active,
            'inactive' => $inactive,
        ];
    }

    /**
     * Reward the referrer (user or influencer) when someone joins via their referral code.
     * Uses AdminReferralSetting for XP per referral; re-uses DbHelper::rewardUserWithPoints.
     */
    public function rewardUserBasedOnReferralJoining(string $referrerUserId): void
    {
        try {
            $referrer = User::find($referrerUserId);
            if (!$referrer) {
                Log::warning('Referrer user not found for referral reward', ['user_id' => $referrerUserId]);
                return;
            }
            $referrer->loadMissing('roles');

            $settings = AdminReferralSetting::first();
            if (!$settings) {
                return;
            }

            $points = $referrer->hasRole(Role::INFLUENCER)
                ? (int) $settings->influencer_earn_xp_per_referral
                : (int) $settings->user_earn_xp_per_referral;

            if ($points <= 0) {
                return;
            }

            DbHelper::rewardUserWithPoints($referrer, $points, 'referral', null, 'earn', 'referral');

            Log::info('Referral reward applied', [
                'referrer_user_id' => $referrerUserId,
                'points'          => $points,
                'role'            => $referrer->role,
            ]);
        } catch (\Throwable $th) {
            Log::error('Error rewarding user based on referral joining', [
                'user_id' => $referrerUserId,
                'error'   => $th->getMessage(),
            ]);
        }
    }

    /**
     * Reward the user who signed up using a referral code (the referred user).
     * Uses AdminReferralSetting::referred_user_earn_xp; when > 0, gives that many points to the new user.
     */
    public function rewardReferredUserForSignup(string $referredUserId): void
    {
        try {
            $referredUser = User::find($referredUserId);
            if (!$referredUser) {
                Log::warning('Referred user not found for signup reward', ['user_id' => $referredUserId]);
                return;
            }

            $settings = AdminReferralSetting::first();
            if (!$settings) {
                return;
            }

            $points = (int) ($settings->referred_user_earn_xp ?? 0);
            if ($points <= 0) {
                return;
            }

            DbHelper::rewardUserWithPoints($referredUser, $points, 'referral_signup', null, 'earn', 'referral');

            Log::info('Referred user signup reward applied', [
                'referred_user_id' => $referredUserId,
                'points'          => $points,
            ]);
        } catch (\Throwable $th) {
            Log::error('Error rewarding referred user for signup', [
                'user_id' => $referredUserId,
                'error'   => $th->getMessage(),
            ]);
        }
    }
}
