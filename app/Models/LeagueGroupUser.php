<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class LeagueGroupUser extends Model
{
    use HasUuid;

    protected $fillable = [
        'league_group_id',
        'league_id',
        'season_id',
        'user_id',
        'weekly_points',
        'final_rank',
        'status',
    ];

    /* ---------------- Relationships ---------------- */

    public function group()
    {
        return $this->belongsTo(LeagueGroup::class, 'league_group_id');
    }

    public function league()
    {
        return $this->belongsTo(League::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function season()
    {
        return $this->belongsTo(LeagueSeason::class, 'season_id');
    }
}
