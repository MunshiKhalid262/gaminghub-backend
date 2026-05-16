<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Interaction extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = ['user_id', 'interactionable_id', 'interactionable_type', 'type'];

    /**
     * Get the parent interactionable model (game, tournament, etc.).
     */
    public function interactionable()
    {
        return $this->morphTo();
    }

    /**
     * Get the user who made the interaction.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
