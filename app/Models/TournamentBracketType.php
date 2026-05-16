<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TournamentBracketType extends Model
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

    /**
     * Relationships
     */
    public function tournaments()
    {
        return $this->hasMany(Tournament::class, 'bracket_type_id');
    }

    /**
     * Booted method for cascade behavior if needed later
     */
    protected static function booted()
    {
        static::deleting(function ($bracketType) {
            if ($bracketType->isForceDeleting()) {
                // Force delete related tournaments if required
                $bracketType->tournaments()->forceDelete();
            } else {
                // Soft delete related tournaments if required
                $bracketType->tournaments()->delete();
            }
        });
    }
}
