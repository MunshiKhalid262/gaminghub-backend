<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeamDispute extends Model
{
    use HasUuid, HasFactory, SoftDeletes;

    protected $table = 'team_disputes';

    protected $fillable = [
        'id',
        'reported_by',
        'team_id',
        'status_id',
        'state',
        'subject',
        'description',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $casts = [
        'state' => 'string',
    ];

    /**
     * Get the user who reported the dispute
     */
    public function reporter()
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /**
     * Get the team that the dispute is about
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the status of the dispute
     */
    public function status()
    {
        return $this->belongsTo(TeamDisputeStatus::class, 'status_id');
    }

    /**
     * Check if the dispute is open
     */
    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    /**
     * Check if the dispute is closed
     */
    public function isClosed(): bool
    {
        return $this->state === 'closed';
    }
}

