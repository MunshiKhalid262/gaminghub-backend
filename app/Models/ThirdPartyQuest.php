<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class ThirdPartyQuest extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'provider_name',
        'api_endpoint',
        'payload_log',
        'quest_id',
        'synced_at',
    ];

    protected $casts = [
        'payload_log' => 'array',
        'synced_at' => 'datetime',
    ];

    public function quest()
    {
        return $this->belongsTo(Quest::class);
    }
}
