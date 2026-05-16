<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class LeagueGroup extends Model
{
    use HasUuid;

    protected $fillable = [
        'league_id',
        'season_id',
        'season_type',
        'week_start',
        'week_end',
        'max_users',
        'status',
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

    public function users()
    {
        return $this->hasMany(LeagueGroupUser::class);
    }

    public function season()
    {
        return $this->belongsTo(LeagueSeason::class, 'season_id');
    }
}
