<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamInvite extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'team_invites';

    protected $fillable = [
        'id',
        'user_id',
        'team_id',
        'manager_id',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * Get the user that was invited to the team.
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the team for which the invite was created.
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the manager who sent the invite.
     */
    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id');
    }
}
