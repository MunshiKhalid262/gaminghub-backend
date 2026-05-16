<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeamPlayStyle extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $table = 'team_play_styles';

    protected $fillable = [
        'id',
        'team_id',
        'play_style_id',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    /**
     * Get the team that owns this play style relationship
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Get the play style
     */
    public function playStyle()
    {
        return $this->belongsTo(PlayStyle::class, 'play_style_id');
    }
}

