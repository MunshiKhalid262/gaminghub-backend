<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;

class QuestSubtask extends Model
{
    use HasUuid, SoftDeletes;

    protected $fillable = [
        'id',
        'quest_id',
        'title',
        'description',
        'points',
        'platform',
        'action_type',
        'button_text',
        'config'
    ];

    protected $casts = [
        'config' => 'array',
    ];

    public function quest()
    {
        return $this->belongsTo(Quest::class);
    }
}
