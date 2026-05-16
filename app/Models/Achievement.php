<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\Translatable;

class Achievement extends Model
{
    use HasUuids, HasFactory, Translatable;

    protected $table = 'achievements';

    protected $fillable = [
        'code',
        'name',
        'description',
        'module',
        'action_type',
        'threshold',
        'ref_id',
        'ref_type',
        'points',
        'icon',
        'is_active',
    ];

    protected $casts = [
        'threshold' => 'integer',
        'points'    => 'integer',
        'is_active' => 'boolean',
    ];

    protected $translatable = ['name', 'description'];

    // -------------------------------------------------------------------------
    // CONSTANTS
    // -------------------------------------------------------------------------

    const MODULES = [
        'creator',
        'podcast',
        'author',
        'mission',
        'league',
        'level',
    ];

    const ACTION_TYPES = [
        'post',
        'view',
        'like_given',
        'got_like',
        'comment_given',
        'got_comment',
        'follower',
        'award_win',
        'mission_complete',
        'league_reach',
        'level_reach',
    ];

    /**
     * Valid action_types per module.
     * Single source of truth — used by controller, seeder, and model scopes.
     */
    const MODULE_ACTION_MAP = [
        'creator' => ['post', 'like_given', 'got_like', 'comment_given', 'got_comment', 'follower', 'award_win'],
        'podcast' => ['post', 'like_given', 'got_like', 'comment_given', 'got_comment'],
        'author'  => ['post', 'view'],
        'mission' => ['mission_complete'],
        'league'  => ['league_reach'],
        'level'   => ['level_reach'],
    ];

    /**
     * Modules that resolve via ref_id/ref_type instead of a numeric threshold.
     */
    const REF_BASED_MODULES = ['league', 'level'];

    // -------------------------------------------------------------------------
    // RELATIONSHIPS
    // -------------------------------------------------------------------------

    /**
     * Polymorphic ref target — resolves to a League or Level model.
     */
    public function ref(): \Illuminate\Database\Eloquent\Relations\MorphTo
    {
        return $this->morphTo('ref', 'ref_type', 'ref_id');
    }

    /**
     * Users who have earned this achievement.
     */
    public function users(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_achievements')
            ->withPivot(['earned_at', 'notified_at'])
            ->withTimestamps();
    }

    // -------------------------------------------------------------------------
    // SCOPES
    // -------------------------------------------------------------------------

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForModule($query, string $module)
    {
        return $query->where('module', $module);
    }

    public function scopeForActionType($query, string $actionType)
    {
        return $query->where('action_type', $actionType);
    }

    /**
     * Primary lookup scope used by the achievement engine when an event fires.
     * e.g. Achievement::forEvent('creator', 'post')->active()->get()
     */
    public function scopeForEvent($query, string $module, string $actionType)
    {
        return $query->where('module', $module)->where('action_type', $actionType);
    }

    // -------------------------------------------------------------------------
    // HELPERS
    // -------------------------------------------------------------------------

    public function isRefBased(): bool
    {
        return in_array($this->module, self::REF_BASED_MODULES, true);
    }

    public function isThresholdBased(): bool
    {
        return !$this->isRefBased();
    }

    /**
     * Check if a given count satisfies this achievement's threshold.
     */
    public function isSatisfiedByCount(int $count): bool
    {
        if ($this->isRefBased()) {
            return false; // ref-based achievements are matched differently
        }

        return $this->threshold !== null && $count >= $this->threshold;
    }

    /**
     * Check if a given ref UUID matches this achievement's target.
     */
    public function isSatisfiedByRef(string $refId): bool
    {
        if (!$this->isRefBased()) {
            return false;
        }

        return $this->ref_id === $refId;
    }
}
