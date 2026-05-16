<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class Stream extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'session_id',
        'user_id',
        'provider_id',
        'username',
        'title',
        'game_name',
        'viewer_count',
        'thumbnail_url',
        'embed_url',
        'stream_page_url',
        'started_at',
        'ended_at',
        'notified_live'
    ];

    protected $dates = ['started_at', 'ended_at'];

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function comments()
    {
        return $this->hasMany(StreamComment::class);
    }

    public function reactions()
    {
        return $this->hasMany(StreamReaction::class);
    }

    public function poll()
    {
        return $this->hasOne(StreamPoll::class);
    }

    public function polls()
    {
        return $this->hasMany(StreamPoll::class);
    }
}
