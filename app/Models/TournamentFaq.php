<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TournamentFaq extends Model
{
    use HasFactory, HasUuid, SoftDeletes, Translatable;

    protected $fillable = [
        'tournament_id',
        'question',
        'answer',
    ];
    protected $translatable = [
        'question',
        'answer',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }
}
