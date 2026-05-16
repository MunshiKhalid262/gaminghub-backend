<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class League extends Model
{
    use HasUuid, Translatable;

    protected $fillable = [
        'name',
        'level',
        'is_active',
        'icon',
        'icon_gradient_one',
        'icon_gradient_two',
    ];

    protected $translatable = [
        'name',
    ];

    /* ---------------- Relationships ---------------- */

    public function rule()
    {
        return $this->hasOne(LeagueRule::class);
    }

    public function groups()
    {
        return $this->hasMany(LeagueGroup::class);
    }

    public function groupUsers()
    {
        return $this->hasMany(LeagueGroupUser::class);
    }

    public function userHistories()
    {
        return $this->hasMany(UserLeagueHistory::class);
    }
}
