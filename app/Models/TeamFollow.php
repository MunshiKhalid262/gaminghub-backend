<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamFollow extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'team_follows';

    protected $fillable = [
        'id',
        'user_id',
        'team_id',
        'created_at',
        'updated_at'
    ];

    /**
     * Get the user that follows the team
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the team that is being followed
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }
}
