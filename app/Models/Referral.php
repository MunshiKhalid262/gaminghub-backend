<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    use HasUuid;

    protected $table = 'referrals';

    protected $fillable = [
        'referral_code_id',
        'referrer_user_id',
        'referred_user_id',
        'joined_at',
        'is_otp_verified',
    ];

    protected $casts = [
        'joined_at'      => 'datetime',
        'is_otp_verified' => 'boolean',
    ];

    /**
     * The referral code that was used.
     */
    public function referralCode()
    {
        return $this->belongsTo(ReferralCode::class, 'referral_code_id');
    }

    /**
     * User who owns the code (referrer).
     */
    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    /**
     * User who joined using the code (referred).
     */
    public function referred()
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

}
