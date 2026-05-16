<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class UserAdState extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'user_id',
        'visitor_id',
        'mappable_id',
        'mappable_type',
        'ad_type',
        'current_sequence',
        'last_seen_at',
        'skipped_at',
        'position',
    ];

    protected $casts = [
        'current_sequence' => 'integer',
        'last_seen_at' => 'datetime',
        'skipped_at' => 'datetime',
    ];

    /* ---------------- Relations ---------------- */

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function mappable()
    {
        return $this->morphTo();
    }

    /* ---------------- Scopes ---------------- */

    public function scopeForUser($query, ?string $userId, ?string $visitorId)
    {
        return $query->where(function ($q) use ($userId, $visitorId) {
            if ($userId) {
                $q->where('user_id', $userId);
            } else {
                $q->where('visitor_id', $visitorId);
            }
        });
    }

    public function scopeForModule($query, string $mappableId, string $mappableType)
    {
        return $query->where([
            'mappable_id' => $mappableId,
            'mappable_type' => $mappableType,
        ]);
    }
}
