<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class LeagueRule extends Model
{
    use HasUuid;

    protected $fillable = [
        'league_id',
        'promote_count',
        'demote_count',
        'group_size',
        'min_weekly_points',
    ];

    /* ---------------- Relationships ---------------- */

    public function league()
    {
        return $this->belongsTo(League::class);
    }
}
