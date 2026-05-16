<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamTournamentOwn extends Model
{
    use HasUuid, SoftDeletes, HasFactory;

    protected $table = 'teams_tournament_own';

    protected $fillable = [
        'id',
        'team_id',
        'tournament_id',
        'won_date',
        'position',
        'prize_amount',
        'prize_currency',
        'notes',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $casts = [
        'won_date' => 'date',
        'position' => 'integer',
        'prize_amount' => 'decimal:2',
    ];

    /**
     * Get the team that won this tournament
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the tournament that was won
     */
    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }
}
