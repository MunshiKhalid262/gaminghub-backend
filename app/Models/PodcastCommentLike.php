<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PodcastCommentLike extends Model
{
    use HasFactory;

    // Uses default auto-increment id — no UUID needed
    protected $fillable = [
        'comment_id',
        'user_id',
    ];

    // ─── Relationships ────────────────────────────────────────────────────────

    public function comment(): BelongsTo
    {
        return $this->belongsTo(PodcastComment::class, 'comment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
