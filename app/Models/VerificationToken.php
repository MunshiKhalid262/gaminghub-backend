<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class VerificationToken extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'user_id',
        'token',
        'expires_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
    ];

    /**
     * Relation: A verification token belongs to a user.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
