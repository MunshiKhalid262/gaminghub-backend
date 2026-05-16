<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Traits\{Translatable};
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

class AwardCategory extends Model
{
    use HasFactory, HasUuid, Translatable, SoftDeletes;

    protected $fillable = [
        'name',
        'module_type',
        'visibility_start_date',
        'visibility_end_date',
        'voting_start_date',
        'voting_end_date',
    ];

    protected $casts = [
        'visibility_start_date' => 'datetime',
        'visibility_end_date' => 'datetime',
        'voting_start_date' => 'datetime',
        'voting_end_date' => 'datetime',
    ];

    protected $translatable = [
        'name',
    ];

    public function nominees(): HasMany
    {
        return $this->hasMany(AwardNominee::class, 'category_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AwardVote::class, 'category_id');
    }
}
