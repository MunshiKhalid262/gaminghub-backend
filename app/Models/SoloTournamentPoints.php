<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class SoloTournamentPoints extends Model
{
    use HasUuid;

    protected $table = 'solo_tournament_points';

    protected $fillable = [
        'tournament_id',
        'player_id',
        'player_name',
        'points',
    ];

    protected $casts = [
        'points' => 'integer',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }

    public function player()
    {
        return $this->belongsTo(User::class, 'player_id');
    }
}
