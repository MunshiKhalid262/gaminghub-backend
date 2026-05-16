<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class StreamPollOption extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'poll_id',
        'option_text',
    ];

    // Relationships
    public function poll()
    {
        return $this->belongsTo(StreamPoll::class, 'poll_id');
    }

    public function votes()
    {
        return $this->hasMany(StreamPollVote::class, 'poll_option_id');
    }
}
