<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\Translatable;

class Status extends Model
{
    use HasUuid, SoftDeletes, HasFactory, Translatable;

    protected $fillable = [
        'id',
        'name',
        'created_at',
        'updated_at',
        'deleted_at'
    ];

    protected $translatable = [
        'name',
    ];

    public function games()
    {
        return $this->hasMany(Game::class);
    }
}
