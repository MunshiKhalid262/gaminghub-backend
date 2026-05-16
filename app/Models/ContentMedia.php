<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\HasUuid;

class ContentMedia extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    public $incrementing = false;
    protected $keyType = 'string';

    protected $table = 'content_media';

    protected $fillable = [
        'id',
        'content_id',
        'file_path',
        'type',
    ];

    protected $casts = [
        'id' => 'string',
        'content_id' => 'string',
        'type' => 'string',
    ];

    /**
     * Allowed types (useful for validation)
     */
    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';

    public static function types(): array
    {
        return [
            self::TYPE_IMAGE,
            self::TYPE_VIDEO,
        ];
    }

    /**
     * Relationship: media belongs to a content item
     */
    public function contentItem()
    {
        return $this->belongsTo(ContentItem::class, 'content_id', 'id');
    }

    /**
     * Scope to filter by type
     */
    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }
}
