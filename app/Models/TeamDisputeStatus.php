<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;

class TeamDisputeStatus extends Model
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
     * Get the disputes with this status
     */
    public function disputes()
    {
        return $this->hasMany(TeamDispute::class, 'status_id');
    }
}

