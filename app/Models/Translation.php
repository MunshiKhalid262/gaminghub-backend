<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;

class Translation extends Model
{
    use HasUuid, SoftDeletes;
    protected $fillable = ['literals'];
    protected $casts = [
        'literals' => 'array',
    ];

    public function translatable()
    {
        return $this->morphTo();
    }
}
