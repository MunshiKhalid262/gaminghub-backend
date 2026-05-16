<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SoloTournamentRegistration extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'solo_tournament_registrations';

    protected $fillable = [
        'id',
        'user_id',
        'tournament_id',
        'created_at',
        'updated_at'
    ];

    /**
     * Get the user that registered for this tournament
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the tournament that the user registered for
     */
    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }
}

