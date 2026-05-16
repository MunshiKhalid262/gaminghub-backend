<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class GameSocial extends Model
{
    use HasUuid, SoftDeletes, Translatable;

    protected $fillable = [
        'game_id',
        'name',
        'url',
    ];

    protected $translatable = [
        'name',
    ];

    public function game()
    {
        return $this->belongsTo(Game::class);
    }
}
