<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TournamentFollow extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'tournament_follows';

    protected $fillable = [
        'id',
        'user_id',
        'tournament_id',
    ];

    /**
     * Get the user that follows the tournament
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the tournament that is being followed
     */
    public function tournament()
    {
        return $this->belongsTo(Tournament::class, 'tournament_id');
    }
}
