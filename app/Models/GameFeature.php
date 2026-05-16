<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\Translatable;

class GameFeature extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $table = 'game_features';

    protected $fillable = [
        'id',
        'game_id',
        'title',
        'description',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $translatable = [
        'title',
        'description',
    ];

    /**
     * Relationships
     */
    public function game()
    {
        return $this->belongsTo(Game::class, 'game_id');
    }
}
