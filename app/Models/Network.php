<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\Translatable;

class Network extends Model
{
    use HasUuid, SoftDeletes, HasFactory, Translatable;

    protected $fillable = [
        'id',
        'name',
        'image',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $translatable = [
        'name',
    ];

    public function games()
    {
        return $this->belongsToMany(Game::class, 'game_networks')
            ->withTimestamps()
            ->using(GameNetwork::class);
    }
}
