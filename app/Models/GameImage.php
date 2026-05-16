<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\Translatable;

class GameImage extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $table = 'game_images';

    protected $fillable = [
        'id',
        'game_id',
        'image_path',
        'is_primary',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $translatable = [
        'image_path',
    ];

    /**
     * Relationships
     */
    public function game()
    {
        return $this->belongsTo(Game::class, 'game_id');
    }

    public function getImageUrlAttribute()
    {
        // Value already set in controller, just return it if present
        return $this->attributes['image_url'] ?? $this->image_url ?? null;
    }
}
