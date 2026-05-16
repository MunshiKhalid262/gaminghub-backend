<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TournamentImage extends Model
{
    use HasUuid, SoftDeletes, Translatable;

    protected $fillable = ['tournament_id', 'image_path', 'is_primary'];
    protected $translatable = ['image_path'];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }
}
