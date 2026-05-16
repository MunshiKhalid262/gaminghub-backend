<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class PodcastCategory extends Model
{
    use HasFactory, HasUuid, Translatable;

    protected $fillable = [
        'name',
        'slug',
    ];

    protected $translatable = [
        'name',
    ];

    // ─── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (PodcastCategory $category) {
            if (empty($category->slug)) {
                $category->slug = Str::slug($category->name);
            }
        });
    }

    // ─── Relationships ────────────────────────────────────────────────────────

    public function podcasts(): BelongsToMany
    {
        return $this->belongsToMany(
            Podcast::class,
            'podcast_category_pivot',
            'category_id',
            'podcast_id'
        )->withTimestamps();
    }
}
