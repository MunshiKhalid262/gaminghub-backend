<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;

class FeaturedCategory extends Model
{
    use HasUuid, HasFactory, Translatable;

    protected $table = 'featured_categories';

    protected $fillable = [
        'id',
        'name',
        'slug',
    ];

    protected $translatable = [
        'name',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (FeaturedCategory $category) {
            $attrs = $category->getAttributes();
            $name = $attrs['name'] ?? null;
            $slug = $attrs['slug'] ?? null;

            // Ensure slug is set on creation
            if (empty($slug) && !empty($name)) {
                $category->slug = Str::slug($name);
            }
        });

        static::updating(function (FeaturedCategory $category) {
            $attrs = $category->getAttributes();
            $name = $attrs['name'] ?? null;

            // If name changed and slug isn't manually overridden, keep them in sync
            if ($category->isDirty('name') && !empty($name)) {
                $category->slug = Str::slug($name);
            }
        });
    }

    public function games()
    {
        return $this->belongsToMany(Game::class, 'featured_category_game')
            ->using(GameFeaturedCategory::class)
            ->withTimestamps();
    }
}

