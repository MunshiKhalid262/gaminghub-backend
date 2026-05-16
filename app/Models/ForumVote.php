<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ForumVote extends Model
{
    use HasUuid;

    protected $table = 'forum_votes';

    protected $fillable = [
        'user_id',
        'votable_type',
        'votable_id',
        'vote',
    ];

    /* ===================== Relationships ===================== */

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function topic()
    {
        return $this->belongsTo(ForumTopic::class, 'votable_id')
            ->where('votable_type', 'topic');
    }

    public function comment()
    {
        return $this->belongsTo(ForumComment::class, 'votable_id')
            ->where('votable_type', 'comment');
    }
}
