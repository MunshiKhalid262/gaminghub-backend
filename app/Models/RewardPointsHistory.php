<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class RewardPointsHistory extends Model
{
    use HasFactory, HasUuid;

    protected $table = 'reward_points_history';

    protected $fillable = [
        'id',
        'user_id',
        'quest_id',
        'source_type',
        'source_id',
        'points',
        'type',            // earn | redeem
        'source',          // quest | referral | achievement (default: quest)
        'points_left',
        'points_used',
        'status',          // active | expired | revoked
    ];

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function quest()
    {
        return $this->belongsTo(Quest::class);
    }
}
