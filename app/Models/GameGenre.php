<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;


class GameGenre extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $fillable = [
        'id',
        'game_id',
        'genre_id',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    public function games()
    {
        return $this->belongsToMany(Game::class)
            ->using(GameGenre::class);
    }
}
