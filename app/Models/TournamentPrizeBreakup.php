<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class TournamentPrizeBreakup extends Model
{
    use HasUuid;

    protected $table = 'tournament_prize_breakup';

    protected $fillable = [
        'tournament_id',
        'place',
        'percentage',
        'amount',
    ];

    protected $casts = [
        'place' => 'integer',
        'percentage' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function tournament()
    {
        return $this->belongsTo(Tournament::class);
    }
}
