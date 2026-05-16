<?php

// app/Models/RefreshToken.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class RefreshToken extends Model
{
    use HasUuid;

    protected $fillable = [
        'public_id','user_id','secret_hash','revoked','replaced_by_token_id',
        'ip_address','user_agent','expires_at'
    ];

    protected $casts = [
        'revoked' => 'bool',
        'expires_at' => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function replacedBy() { return $this->belongsTo(self::class, 'replaced_by_token_id'); }
}
