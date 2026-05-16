<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;

class ForumTag extends Model
{
    use HasUuid;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'forum_tags';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'id',
        'name',
        'slug',
        'description',
        'created_by',
        'is_active',
    ];

    /**
     * Get the forum topics associated with the tag.
     */
    public function topics()
    {
        return $this->belongsToMany(ForumTopic::class, 'forum_topic_tags');
    }
}
