<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeamNote extends Model
{
    use HasUuid, HasFactory, SoftDeletes;

    protected $table = 'team_notes';

    protected $fillable = [
        'id',
        'team_id',
        'created_by',
        'title',
        'description',
        'type',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Get the team that this note belongs to.
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the user who created this note.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
