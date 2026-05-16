<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class AdClick extends Model
{
    use HasUuid, HasFactory;

    protected $fillable = [
        'id',
        'ad_id',
        'blog_id',
        'forum_topic_id',
        'user_id',
        'visitor_id',
        'language',
        'ip',
        'user_agent',
        'created_at',
        'updated_at',
    ];

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function blog()
    {
        return $this->belongsTo(Blog::class);
    }
}
