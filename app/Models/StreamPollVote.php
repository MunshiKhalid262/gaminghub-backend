<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class StreamPollVote extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'poll_option_id',
        'user_id',
    ];

    // Relationships
    public function option()
    {
        return $this->belongsTo(StreamPollOption::class, 'poll_option_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
