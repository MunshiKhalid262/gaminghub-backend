<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamsTournamentRegistration extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'teams_tournament_registrations';

    protected $fillable = [
        'id',
        'team_id',
        'tournament_id',
        'created_at',
        'updated_at'
    ];

    /**
     * Get the team that registered for this tournament
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the tournament that the team registered for
     */
    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }
}
