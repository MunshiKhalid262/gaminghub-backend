<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

class GameNetwork extends Pivot
{
    use HasUuid, SoftDeletes;

    protected $fillable = [
        'id',
        'game_id',
        'network_id',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    // Network model
    public function games()
    {
        return $this->belongsToMany(Game::class)
            ->using(GameNetwork::class);
    }
}
