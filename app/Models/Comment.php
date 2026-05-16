<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Comment extends Model
{
    use HasUuid, HasFactory;

    protected $fillable = [
        'id',
        'content_item_id',
        'user_id',
        'parent_id',
        'content',
        'like_count',
    ];

    // Relationships
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function post()
    {
        return $this->belongsTo(ContentItem::class, 'content_item_id');
    }

    public function replies()
    {
        // return $this->hasMany(Comment::class, 'parent_id');
        return $this->hasMany(Comment::class, 'parent_id')
            ->with([
                'user:id,name,avatar',
                'likes',
                'replies' // recursive loading
            ]);
    }

    // Parent comment (if this is a reply)
    public function parent()
    {
        return $this->belongsTo(Comment::class, 'parent_id');
    }

    public function likes()
    {
        return $this->hasMany(CommentLike::class);
    }

    // 💡 Helper
    public function isLikedBy($userId): bool
    {
        return $this->likes()->where('user_id', $userId)->exists();
    }
}
