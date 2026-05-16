<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TournamentStatus extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $fillable = [
        'name',
        'display_name',
        'description',
    ];

    protected $translatable = [
        'name',
        'display_name',
        'description',
    ];

    public function tournaments()
    {
        return $this->hasMany(Tournament::class, 'status_id');
    }
}
