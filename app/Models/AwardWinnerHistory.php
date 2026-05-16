<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AwardWinnerHistory extends Model
{
    use HasUuids;

    protected $fillable = [
        'category_id',
        'nominee_id',
        'declared_at',
        'removed_at'
    ];

    public function category()
    {
        return $this->belongsTo(AwardCategory::class, 'category_id')->withTrashed();
    }

    public function nominee()
    {
        return $this->belongsTo(AwardNominee::class, 'nominee_id')->withTrashed();
    }
}
