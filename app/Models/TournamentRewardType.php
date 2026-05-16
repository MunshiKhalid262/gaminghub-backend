<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class TournamentRewardType extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'name',
        'display_name',
        'description',
    ];

    public function tournaments()
    {
        return $this->hasMany(Tournament::class, 'tournament_reward_type_id');
    }
}
