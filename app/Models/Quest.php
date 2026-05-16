<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\Translatable;
use App\Services\Storage\S3StorageService;

class Quest extends Model
{
    use HasUuid, SoftDeletes, Translatable;

    protected $fillable = [
        'id',
        'title',
        'slug',
        'category',
        'module',
        'description',
        'image',
        'type',
        'points',
        'platform',
        'action_type',
        'button_text',
        'streak_enabled',
        'required_days',
        'bonus_points',
        'is_permanent',
        'start_date',
        'end_date',
        'expired_at',
        'auto_approval',
        'config',
        'is_active',
        'status',
        'created_at',
        'updated_at',
    ];

    protected $translatable = [
        'title',
        'description',
    ];

    protected $casts = [
        'config' => 'array',
        'is_active' => 'boolean',
    ];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): ?string
    {
        if (!$this->image) {
            return null;
        }
        return app(S3StorageService::class)->presignedDownloadUrl($this->image, config('app.aws_temp_url_expires'));
    }

    public function subtasks()
    {
        return $this->hasMany(QuestSubtask::class);
    }

    public function completions()
    {
        return $this->hasMany(QuestCompletion::class);
    }

    public function completionForUser($userId)
    {
        return $this->completions()->where('user_id', $userId)->exist();
    }
}
