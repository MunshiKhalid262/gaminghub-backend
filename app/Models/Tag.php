<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = ['name'];

    /**
     * Get all of the games that are assigned this tag.
     */
    public function games()
    {
        return $this->morphedByMany(Game::class, 'taggable', 'tag_mappings');
    }

    /**
     * Get all of the tournaments that are assigned this tag.
     */
    public function tournaments()
    {
        return $this->morphedByMany(Tournament::class, 'taggable', 'tag_mappings');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_tag_mappings');
    }
}
