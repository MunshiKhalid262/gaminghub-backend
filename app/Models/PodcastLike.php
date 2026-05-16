<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PodcastLike extends Model
{
    use HasFactory;

    // Uses default auto-increment id — no UUID needed for a simple pivot-like table
    protected $fillable = [
        'podcast_id',
        'user_id',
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
}
