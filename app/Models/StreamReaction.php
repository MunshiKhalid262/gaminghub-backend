<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class StreamReaction extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'stream_id',
        'user_id',
        'reaction_type',
    ];

    // Relationships
    public function stream()
    {
        return $this->belongsTo(Stream::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
