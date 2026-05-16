<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class BlogImage extends Model
{
    use HasFactory, HasUuid, Translatable;

    protected $table = 'blog_images';

    protected $fillable = [
        'id',
        'blog_id',
        'image_path',
        'is_primary',
        'created_at',
        'updated_at',
    ];

    /**
     * Relationships
     */
    public function blog()
    {
        return $this->belongsTo(Blog::class, 'blog_id');
    }

    public function getImageUrlAttribute()
    {
        // Value already set in controller, just return it if present
        return $this->attributes['image_url'] ?? $this->image_url ?? null;
    }
}
