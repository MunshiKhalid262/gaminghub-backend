<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Testing\Fluent\Concerns\Has;

class ForumComment extends Model
{
    use HasUuid;

    protected $table = 'forum_comments';

    protected $fillable = [
        'topic_id',
        'user_id',
        'body',
        'is_hidden',
        'is_flagged',
        'upvote_count',
        'downvote_count',
        'parent_id',
    ];

    protected $casts = [
        'is_hidden'  => 'boolean',
        'is_flagged' => 'boolean',
        'upvote_count'   => 'integer',
        'downvote_count' => 'integer',
    ];

    /* ===================== Relationships ===================== */

    public function topic()
    {
        return $this->belongsTo(ForumTopic::class, 'topic_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function votes()
    {
        return $this->hasMany(ForumVote::class, 'votable_id')
            ->where('votable_type', 'comment');
    }

    public function flags()
    {
        return $this->hasMany(ForumFlag::class, 'flagged_id')
            ->where('flagged_type', 'comment');
    }

    public function parent()
    {
        return $this->belongsTo(ForumComment::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(ForumComment::class, 'parent_id')
            ->where('is_hidden', false)
            ->with('author:id,name,avatar'); // eager load author for replies
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
