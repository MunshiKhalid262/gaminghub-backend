<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SuperAdClick extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'id',
        'ad_id',
        'user_id',
        'visitor_id',
        'language',
        'context_type',
        'context_id',
        'ip',
        'user_agent'
    ];

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }
}
