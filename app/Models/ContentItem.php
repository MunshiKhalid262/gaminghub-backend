<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\{Translatable, Taggable};
use App\Interfaces\Taggable as TaggableInterface;
use \App\Contracts\Nomineable;

class ContentItem extends Model implements TaggableInterface, Nomineable
{
    use HasUuid, HasFactory, Translatable, Taggable, SoftDeletes;

    public $incrementing = false;     // important for UUIDs
    protected $keyType = 'string';       // PK is string (UUID)

    protected $fillable = [
        'id',
        'description',
        'type',          // enum: text, image, video
        'status',        // enum: inactive, active
        'user_id',
        'game_id',
        'created_by',
        'updated_by',
        'comment',
        'comment_like',
        'like',
        'list_view'
    ];

    protected $dates = ['deleted_at']; // helps with Carbon formatting

    // public function tags()
    // {
    //     return $this->morphToMany(Tag::class, 'taggable');
    // }

    public function media()
    {
        return $this->hasMany(ContentMedia::class, 'content_id', 'id');
    }

    public function created_by()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function game()
    {
        return $this->belongsTo(Game::class, 'game_id', 'id');
    }

    public function getAwardDisplayData(): array
    {
        $this->loadMissing(['translations', 'media']);

        // SAFE translation apply
        if (method_exists($this, 'applyTranslations') && $this->relationLoaded('translations')) {
            $this->applyTranslations();
        }

        $imageUrl = null;
        $firstMedia = $this->media->first();

        $mediaPath = $firstMedia->file_path ?? null; // was: media_url ?? path

        if ($mediaPath) {
            if (str_starts_with($mediaPath, 'http')) {
                $imageUrl = $mediaPath;
            } else {
                try {
                    $storage = app(\App\Services\Storage\S3StorageService::class);
                    $imageUrl = $storage->presignedDownloadUrl($mediaPath, config('app.aws_temp_url_expires', 60));
                } catch (\Throwable $e) {
                    $imageUrl = null;
                }
            }
        }

        $title = $this->description
            ? \Illuminate\Support\Str::limit($this->description, 50)
            : ($this->created_by->name ?? 'Creator') . "'s Post";

        return [
            'id'          => $this->id,
            'title'       => $title,
            'description' => $this->description,
            'slug'        => null,
            'image'       => $imageUrl,
        ];
    }
}
