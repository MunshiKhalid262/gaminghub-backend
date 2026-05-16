<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ForumTopicImage extends Model
{
    protected $fillable = [
        'topic_id',
        'title',
        'image',
        'type',
    ];

    public function topic()
    {
        return $this->belongsTo(ForumTopic::class, 'topic_id');
    }
}
