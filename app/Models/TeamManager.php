<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeamManager extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $table = 'team_managers';

    protected $fillable = [
        'id',
        'user_id',
        'team_id',
        'is_admin_approved',
        'is_active',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $casts = [
        'is_admin_approved' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Get the user that is a manager
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the team that the user manages
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }
}
