<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamMemberForTournament extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'team_members_for_tournament';

    protected $fillable = [
        'id',
        'tournament_id',
        'team_id',
        'member_id',
        'member_type',
        'created_at',
        'updated_at'
    ];

    /**
     * Get the tournament
     */
    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }

    /**
     * Get the team
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the member (user)
     */
    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }
}
