<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamTrophyOwn extends Model
{
    use HasUuid, SoftDeletes, HasFactory;

    protected $table = 'teams_trophies_own';

    protected $fillable = [
        'id',
        'team_id',
        'trophy_id',
        'won_date',
        'trophy_name',
        'description',
        'source',
        'notes',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $casts = [
        'won_date' => 'date',
    ];

    /**
     * Get the team that won this trophy
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }
}
