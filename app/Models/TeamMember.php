<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamMember extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'team_members';

    protected $fillable = [
        'id',
        'user_id',
        'team_id',
        'is_admin_approved',
        'is_manager_approved',
        'created_at',
        'updated_at'
    ];

    protected $casts = [
        'is_admin_approved' => 'boolean',
        'is_manager_approved' => 'boolean',
    ];

    /**
     * Get the user that is a member of the team
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the team that the user is a member of
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Determine if the member is approved by either admin or manager.
     */
    public function isApproved(): bool
    {
        return (bool) ($this->is_admin_approved || $this->is_manager_approved);
    }
}
