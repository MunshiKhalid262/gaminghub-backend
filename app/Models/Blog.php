<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\{Translatable, Taggable};
use App\Interfaces\Taggable as TaggableInterface;
use App\Constants\Role;
use \App\Contracts\Nomineable;

class Blog extends Model implements TaggableInterface, Nomineable
{
    use HasUuid, HasFactory, Translatable, Taggable;

    protected $fillable = [
        'id',
        'title',
        'slug',
        'summary',
        'content',
        'category_id',
        'game_id',
        'status',
        'rejection_note',
        'rejected_by',
        'rejected_at',
        'author',
        'is_published',
        'is_featured',
        'published_at',
        'featured_at',
        'created_at',
        'updated_at',
        'list_view',
        'detail_view',
        'like',
        'publish_languages',
        'created_by',
        'updated_by',
        'assigned_by',
    ];

    protected $casts = [
        'publish_languages' => 'array',
        'is_published' => 'boolean',
        'is_featured' => 'boolean',
        'published_at' => 'datetime',
        'featured_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    protected $translatable = [
        'title',
        'summary',
        'content',
    ];

    // Default values for list_view and detail_view
    protected static function booted()
    {
        static::creating(function ($blog) {
            $blog->list_view = $blog->list_view ?? 20;
            $blog->detail_view = $blog->detail_view ?? 30;
        });
    }

    public function images()
    {
        return $this->hasMany(BlogImage::class);
    }

    public function adMappings()
    {
        return $this->morphMany(AdMapping::class, 'mappable')
            ->orderBy('sequence');
    }

    public function bannerAds()
    {
        return $this->adMappings()
            ->whereHas('ad', fn($q) => $q->where('type', 'banner'));
    }

    public function interstitialAds()
    {
        return $this->adMappings()
            ->whereHas('ad', fn($q) => $q->where('type', 'interstitial'));
    }

    public function scopeVisibleTo($query, $user = null)
    {
        if (!$user) {
            return $query; // no auth user → no restriction
        }
        $user->loadMissing('roles');

        if ($user->hasRole(Role::AUTHOR)) {
            return $query->where('created_by', $user->id);
        }

        // Admin (or other roles)
        return $query;
    }

    public function category()
    {
        return $this->belongsTo(BlogCategory::class, 'category_id');
    }

    public function game()
    {
        return $this->belongsTo(Game::class, 'game_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function assignor()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function rejector()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    // ─── Status Helpers ───────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function getAwardDisplayData(): array
    {
        $imageUrl = null;

        $image = $this->images
            ->where('is_primary', true)
            ->first() ?? $this->images->first();

        $imagePath = $image->image_path ?? null;

        if ($imagePath) {
            if (str_starts_with($imagePath, 'http')) {
                $imageUrl = $imagePath;
            } else {
                try {
                    $storage = app(\App\Services\Storage\S3StorageService::class);
                    $imageUrl = $storage->presignedDownloadUrl(
                        $imagePath,
                        config('app.aws_temp_url_expires', 60)
                    );
                } catch (\Throwable $e) {
                    $imageUrl = null;
                }
            }
        }

        return [
            'id'          => $this->id,
            'title'       => $this->title ?? 'Untitled Blog',
            'description' => $this->summary,
            'slug'        => $this->slug,
            'image'       => $imageUrl,
        ];
    }
}
