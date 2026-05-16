<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class TeamsScoreHistory extends Model
{
    use HasFactory, HasUuid;

    protected $table = 'teams_score_history';

    protected $fillable = [
        'id',
        'team_id',
        'quest_id',
        'points',
        'type',            // earn | redeem
        'points_left',
        'points_used',
        'status',          // active | expired | revoked
    ];

    // Relationships
    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function quest()
    {
        return $this->belongsTo(Quest::class);
    }
}

