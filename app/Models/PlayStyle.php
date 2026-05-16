<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class PlayStyle extends Model
{
    use HasUuid, HasFactory;

    protected $fillable = [
        'id',
        'name',
        'created_at',
        'updated_at'
    ];

    /**
     * Get teams that have this play style
     */
    public function teams()
    {
        return $this->belongsToMany(Team::class, 'team_play_styles')
            ->withTimestamps()
            ->using(TeamPlayStyle::class);
    }
}

