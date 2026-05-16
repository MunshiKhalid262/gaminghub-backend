<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class Level extends Model
{
    use HasUuid;

    protected $fillable = [
        'level',
        'from_points',
        'to_points',
    ];

    public function users()
    {
        return $this->hasMany(User::class, 'level_id');
    }
}
