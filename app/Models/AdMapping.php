<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AdMapping extends Model
{
    use HasUuid, HasFactory;

    protected $fillable = [
        'ad_id',
        'mappable_id',
        'mappable_type',
        'sequence',
        'custom_ad_interval',
        'custom_skip_interval',
        'skip_behavior',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'custom_ad_interval' => 'integer',
        'custom_skip_interval' => 'integer',
    ];

    /* ---------------- Relations ---------------- */

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }

    public function mappable()
    {
        return $this->morphTo();
    }
}
