<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AdminReferralSetting extends Model
{
    use HasFactory;

    protected $table = 'admin_referral_settings';

    protected $fillable = [
        'user_earn_xp_per_referral',
        'influencer_earn_xp_per_referral',
        'referred_user_earn_xp',
    ];

    protected $casts = [
        'user_earn_xp_per_referral' => 'integer',
        'influencer_earn_xp_per_referral' => 'integer',
        'referred_user_earn_xp' => 'integer',
    ];
}
