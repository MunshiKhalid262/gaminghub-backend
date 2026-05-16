<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;

class LeagueSeason extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'type',
        'start_at',
        'end_at',
        'auto_reset',
        'status',
        'is_active',
        'activated_at',
        'closed_at',
        'notes',
    ];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'activated_at' => 'datetime',
        'closed_at' => 'datetime',
        'is_active' => 'boolean',
        'auto_reset' => 'boolean',
    ];

    public function groups()
    {
        return $this->hasMany(LeagueGroup::class, 'season_id');
    }

    public function histories()
    {
        return $this->hasMany(UserLeagueHistory::class, 'season_id');
    }
}
