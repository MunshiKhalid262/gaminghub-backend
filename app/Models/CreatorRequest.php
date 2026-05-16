<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;

class CreatorRequest extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'id',
        'user_id',
        'status',
        'approved_by',
        'approved_at',
        'admin_note'
    ];

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
