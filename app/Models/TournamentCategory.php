<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;

class TournamentCategory extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $table = 'tournament_categories';
    public $incrementing = false; // UUID primary key
    protected $keyType = 'string';

    protected $fillable = [
        'tournament_id',
        'tournament_bracket_type_id',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }

    public function bracketType()
    {
        return $this->belongsTo(TournamentBracketType::class, 'tournament_bracket_type_id');
    }
}
