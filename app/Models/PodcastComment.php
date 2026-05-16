<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;

class PodcastComment extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'podcast_id',
        'user_id',
        'body',
    ];

    // ─── Relationships ────────────────────────────────────────────────────────

    public function podcast(): BelongsTo
    {
        return $this->belongsTo(Podcast::class, 'podcast_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Likes on this individual comment.
     */
    public function likes(): HasMany
    {
        return $this->hasMany(PodcastCommentLike::class, 'comment_id');
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    public function getLikeCountAttribute(): int
    {
        return $this->likes()->count();
    }

    public function isOwnedBy(string $userId): bool
    {
        return $this->user_id === $userId;
    }
}
