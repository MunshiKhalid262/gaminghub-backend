<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ReferralShareBaseUrl extends Model
{
    use HasUuid;

    protected $table = 'referral_share_base_urls';

    protected $fillable = [
        'base_url',
        'label',
    ];
}
