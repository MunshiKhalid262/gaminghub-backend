<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TournamentRule extends Model
{
    use HasUuid, SoftDeletes, Translatable;

    protected $fillable = ['tournament_id', 'rule_text'];
    protected $translatable = ['rule_text'];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }
}
