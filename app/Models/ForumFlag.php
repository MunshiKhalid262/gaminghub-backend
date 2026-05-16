<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class ForumFlag extends Model
{
    use HasUuid;

    // Set timestamps if you want to track when a flag was created
    public $timestamps = true;

    protected $table = 'forum_flags';

    protected $fillable = [
        'user_id',          // track who flagged
        'flagged_type',     // 'topic' or 'comment'
        'flagged_id',
        'reason',
        'confidence_score',
    ];

    /* ===================== Relationships ===================== */

    // Polymorphic relationship
    public function flagged()
    {
        return $this->morphTo();
    }

    // User who flagged
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    // Optional convenience helpers (still fine to keep)
    public function topic()
    {
        return $this->belongsTo(ForumTopic::class, 'flagged_id')
            ->where('flagged_type', 'topic');
    }

    public function comment()
    {
        return $this->belongsTo(ForumComment::class, 'flagged_id')
            ->where('flagged_type', 'comment');
    }
}
