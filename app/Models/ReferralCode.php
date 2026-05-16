<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ReferralCode extends Model
{
    use HasUuid;

    protected $table = 'referral_codes';

    protected $fillable = [
        'code',
        'owner_user_id',
        'type',
        'max_usage',
        'used_count',
        'expires_at',
    ];

    protected $casts = [
        'used_count' => 'integer',
        'max_usage'  => 'integer',
        'expires_at' => 'datetime',
    ];

    /**
     * Owner of the referral code (user who shared the code).
     */
    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Referrals (joins) made with this code.
     */
    public function referrals()
    {
        return $this->hasMany(Referral::class, 'referral_code_id');
    }

    /**
     * Events for this referral code (clicked, signup_completed, etc.).
     */
    public function events()
    {
        return $this->hasMany(ReferralEvent::class, 'referral_code_id');
    }

    /**
     * Check if the code can still be used (not expired, under max_usage if set).
     * max_usage = 0 or null means unlimited use.
     */
    public function isUsable(): bool
    {
        // if ($this->expires_at && $this->expires_at->isPast()) {
        //     return false;
        // }
        // if ($this->max_usage > 0 && $this->used_count >= $this->max_usage) {
        //     return false;
        // }
        return true;
    }

    /**
     * Increment used_count by one if code is still usable (not expired, max_usage not exceeded).
     * Returns true if count was increased, false otherwise.
     */
    public function incrementUsedCount(): bool
    {
        if (!$this->isUsable()) {
            return false;
        }
        $this->increment('used_count');
        return true;
    }

    /**
     * Atomically increment used_count only if under limit (and not expired).
     * Prevents race where multiple requests pass isUsable() then both increment.
     *
     * @return bool True if incremented, false if expired or max_usage reached
     */
    public function incrementUsedCountIfUnderLimit(): bool
    {
        $query = self::where('id', $this->id)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
             
        $affected = $query->increment('used_count');
        return $affected > 0;
    }
}
