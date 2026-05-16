<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use \App\Contracts\Nomineable;

class Podcast extends Model implements Nomineable
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $fillable = [
        'title',
        'description',
        'youtube_url',
        'type',
        'thumbnail_url',
        'status',
        'is_active',
        'is_featured',
        'is_live',
        'created_by',
    ];

    protected $casts = [
        'is_active'   => 'boolean',
        'is_featured' => 'boolean',
        'is_live'     => 'boolean',
    ];

    protected $translatable = [
        'title',
        'description',
    ];

    // ─── Constants ────────────────────────────────────────────────────────────

    const STATUS_PENDING  = 'pending';
    const STATUS_APPROVED = 'approved';
    const STATUS_REJECTED = 'rejected';

    const TYPE_VIDEO      = 'video';
    const TYPE_LIVESTREAM = 'livestream';

    // ─── Relationships ────────────────────────────────────────────────────────

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            PodcastCategory::class,
            'podcast_category_pivot',
            'podcast_id',
            'category_id'
        )->withTimestamps();
    }

    public function approvalLogs(): HasMany
    {
        return $this->hasMany(PodcastApprovalLog::class, 'podcast_id')
            ->latest('reviewed_at');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(PodcastLike::class, 'podcast_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(PodcastComment::class, 'podcast_id')
            ->latest();
    }

    // ─── Scopes ──────────────────────────────────────────────────────────────

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVED)
            ->where('is_active', true);
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->published()->where('is_featured', true);
    }

    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeInCategory(Builder $query, string $categoryId): Builder
    {
        return $query->whereHas(
            'categories',
            fn($q) =>
            $q->where('podcast_categories.id', $categoryId)
        );
    }

    public function scopeByCreator(Builder $query, string $userId): Builder
    {
        return $query->where('created_by', $userId);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_APPROVED && $this->is_active;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function getLikeCountAttribute(): int
    {
        return $this->likes()->count();
    }

    public function getCommentCountAttribute(): int
    {
        return $this->comments()->count();
    }

    public function getAwardDisplayData(): array
    {
        if (method_exists($this, 'translations') && !$this->relationLoaded('translations')) {
            $this->load('translations');
        }

        if (method_exists($this, 'applyTranslations')) {
            $this->applyTranslations();
        }
        
        $imageUrl = $this->thumbnail_url;

        // If it's an S3 key (doesn't start with http), generate a presigned URL
        if ($imageUrl && !str_starts_with($imageUrl, 'http')) {
            try {
                $storage = app(\App\Services\Storage\S3StorageService::class);
                $imageUrl = $storage->presignedDownloadUrl($imageUrl, config('app.aws_temp_url_expires', 60));
            } catch (\Throwable $e) {
                $imageUrl = null;
            }
        }

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'slug' => null,
            'image' => $imageUrl,
        ];
    }
}
