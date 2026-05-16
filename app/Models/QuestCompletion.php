<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class QuestCompletion extends Model
{
    use HasFactory, HasUuid;

    protected $table = 'quests_completions';
    protected $fillable = [
        'id',
        'user_id',
        'quest_id',
        'status',
        'proof_screenshot',
        'proof_url',
        'claimed_at',
        'approved_at',
        'approved_by',
        'admin_comment',
        'is_bonus_claim'
    ];

    protected $casts = [
        'claimed_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    // Relationships
    public function quest()
    {
        return $this->belongsTo(Quest::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
