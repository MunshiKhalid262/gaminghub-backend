<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

class GamePlatform extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $fillable = [
        'id',
        'game_id',
        'platform_id',
        'url',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    public function games()
    {
        return $this->belongsToMany(Game::class)
            ->using(GamePlatform::class);
    }
}
