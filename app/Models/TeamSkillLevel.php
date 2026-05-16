<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeamSkillLevel extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $table = 'team_skill_levels';

    protected $fillable = [
        'id',
        'team_id',
        'skill_level_id',
        'created_at',
        'updated_at',
        'deleted_at'
    ];
}

