<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SkillLevel extends Model
{
    use HasUuid, HasFactory;

    protected $fillable = [
        'id',
        'name',
        'created_at',
        'updated_at'
    ];

    /**
     * Get teams that have this skill level
     */
    public function teams()
    {
        return $this->belongsToMany(Team::class, 'team_skill_levels')
            ->withTimestamps()
            ->using(TeamSkillLevel::class);
    }
}

