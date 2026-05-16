<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use \App\Contracts\Nomineable;

class ForumTopic extends Model implements Nomineable
{
    use HasUuid;

    protected $table = 'forum_topics';

    protected $fillable = [
        'user_id',
        'locale',
        'title',
        'slug',
        'body',
        'status',
        'rejection_reason',
        'approved_by',
        'approved_at',
        'is_hidden',
        'is_flagged',
        'upvote_count',
        'downvote_count',
        'comment_count',
        'ai_decision',
        'ai_reason',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
        'is_hidden'   => 'boolean',
        'upvote_count'   => 'integer',
        'downvote_count' => 'integer',
        'comment_count'  => 'integer',
    ];

    /* ===================== Relationships ===================== */

    public function author()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function comments()
    {
        return $this->hasMany(ForumComment::class, 'topic_id');
    }

    public function votes()
    {
        return $this->hasMany(ForumVote::class, 'votable_id')
            ->where('votable_type', 'topic');
    }

    public function flags()
    {
        return $this->hasMany(ForumFlag::class, 'flagged_id')
            ->where('flagged_type', 'topic');
    }

    /* ===================== Scopes ===================== */

    public function scopeApproved($query)
    {
        return $query->where([
            ['status', '=', 'approved'],
            ['is_hidden', '=', false],
            ['is_flagged', '=', false],
        ]);
    }

    public function scopeForLocale($query, string $locale)
    {
        return $query->where('locale', $locale);
    }

    public function images()
    {
        return $this->hasMany(ForumTopicImage::class, 'topic_id');
    }

    public function tags()
    {
        return $this->belongsToMany(
            ForumTag::class,
            'forum_topic_tags'
        )
            ->using(ForumTopicTag::class)
            ->withPivot('id')
            ->withTimestamps();
    }

    public function getAwardDisplayData(): array
    {
        $imageUrl = null;
        $firstImage = $this->images->first();

        if ($firstImage && $firstImage->image) {
            $imageUrl = $firstImage->image; // Forum topic images save full URLs based on your previous code
        }

        return [
            'id'    => $this->id,
            'title' => $this->title,
            'description' => $this->body,
            'slug' => $this->slug,
            'image' => $imageUrl,
        ];
    }
}
