<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class TeamTournamentPoints extends Model
{
    use HasUuid;

    protected $table = 'team_tournament_points';

    protected $fillable = [
        'tournament_id',
        'team_id',
        'team_name',
        'points',
    ];

    protected $casts = [
        'points' => 'integer',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }
}
