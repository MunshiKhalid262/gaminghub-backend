<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class GameGameplayFeature extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $table = 'game_gameplay_features';

    protected $fillable = [
        'id',
        'game_id',
        'title',
        'description',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    protected $translatable = [
        'title',
        'description',
    ];

    public function game()
    {
        return $this->belongsTo(Game::class, 'game_id');
    }
}

