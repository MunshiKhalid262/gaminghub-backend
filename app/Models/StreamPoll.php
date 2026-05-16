<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class StreamPoll extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'stream_id',
        'question',
        'starts_at',
        'ends_at',
    ];

    protected $dates = ['starts_at', 'ends_at'];

    // Relationships
    public function stream()
    {
        return $this->belongsTo(Stream::class);
    }

    public function options()
    {
        return $this->hasMany(StreamPollOption::class, 'poll_id');
    }

    public function votes()
    {
        return $this->hasManyThrough(StreamPollVote::class, StreamPollOption::class, 'poll_id', 'poll_option_id');
    }
}
