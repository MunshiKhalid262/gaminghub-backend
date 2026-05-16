<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TeamBlockList extends Model
{
    use HasUuid, HasFactory;

    protected $table = 'team_block_list';

    protected $fillable = [
        'id',
        'team_id',
        'user_id',
        'created_at',
        'updated_at'
    ];

    /**
     * Get the user that is blocked
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the team that blocked the user
     */
    public function team()
    {
        return $this->belongsTo(Team::class, 'team_id');
    }
}
