<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class UserLeagueHistory extends Model
{
    use HasUuid;

    protected $fillable = [
        'user_id',
        'league_id',
        'season_id',
        'league_group_id',
        'week_start',
        'week_end',
        'final_rank',
        'weekly_points',
        'result',
    ];

    protected $casts = [
        'week_start' => 'date',
        'week_end'   => 'date',
    ];

    /* ---------------- Relationships ---------------- */

    public function league()
    {
        return $this->belongsTo(League::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function leagueGroup()
    {
        return $this->belongsTo(LeagueGroup::class);
    }

    public function season()
    {
        return $this->belongsTo(LeagueSeason::class, 'season_id');
    }
}
