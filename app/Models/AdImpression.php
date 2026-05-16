<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AdImpression extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'ad_id',
        'mappable_id',
        'mappable_type',
        'user_id',
        'visitor_id',
        'language',
        'action',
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
