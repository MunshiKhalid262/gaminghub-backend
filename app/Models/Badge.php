<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

class Badge extends Model
{
    use HasUuid;

    protected $fillable = [
        'code',
        'name',
        'description',
        'icon',
        'is_auto',
        'trigger',
        'rules',
        'is_active',
    ];

    protected $casts = [
        'is_auto' => 'boolean',
        'is_active' => 'boolean',
        'rules' => 'array',
    ];

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_badges')
            ->withPivot('assigned_by', 'assigned_at');
    }
}
