<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Traits\HasUuid;

class PodcastApprovalLog extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'podcast_id',
        'action',
        'note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    // ─── Constants ────────────────────────────────────────────────────────────

    const ACTION_APPROVED = 'approved';
    const ACTION_REJECTED = 'rejected';

    // ─── Relationships ────────────────────────────────────────────────────────

    public function podcast(): BelongsTo
    {
        return $this->belongsTo(Podcast::class, 'podcast_id');
    }

    /**
     * The Super Admin who performed this review action.
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
