<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\{Translatable, Taggable};
use App\Interfaces\Taggable as TaggableInterface;
use App\Constants\Role;
use \App\Contracts\Nomineable;

class Game extends Model implements TaggableInterface, Nomineable
{
    use HasUuid, SoftDeletes, HasFactory, Translatable, Taggable;

    protected $fillable = [
        'id',
        'status_id',
        'title',
        'tagline',
        'description',
        'release_date',
        'download_count',
        'developer',
        'age_rating',
        'in_app_purchases',
        'size',
        'download_link',
        'website_link',
        'remarks',
        'active',
        'created_at',
        'updated_at',
        'deleted_at',
        'list_view',
        'detail_view',
        'download',
        'like',
        // User Created Games Fields
        'user_created_games_trailer_url',
        'user_created_games_support_contact_email',
        'user_created_games_anti_cheat_notes',
        'user_created_games_legal_rights_confirmation',
        'user_created_games_submitted_date',
        'user_created_games_approve_date',
        'user_created_games_category',
        'user_created_games_rejection_remarks',
        'user_created_games_user_id',
        'created_by',
        'updated_by',
    ];

    protected $translatable = [
        'title',
        'tagline',
        'description',
    ];

    public function status()
    {
        return $this->belongsTo(Status::class);
    }

    public function features()
    {
        return $this->hasMany(GameFeature::class);
    }

    public function gameplayFeatures()
    {
        return $this->hasMany(GameGameplayFeature::class);
    }

    public function images()
    {
        return $this->hasMany(GameImage::class);
    }

    public function genres()
    {
        return $this->belongsToMany(Genre::class, 'game_genres')
            ->withTimestamps()
            ->using(GameGenre::class);
    }

    public function networks()
    {
        return $this->belongsToMany(Network::class, 'game_networks')
            ->withTimestamps()
            ->using(GameNetwork::class);
    }

    public function platforms()
    {
        return $this->belongsToMany(Platform::class, 'game_platforms')
            ->withTimestamps()
            ->withPivot('url')
            ->using(GamePlatform::class);
    }

    public function tournaments()
    {
        return $this->hasMany(Tournament::class);
    }

    public function socials()
    {
        return $this->hasMany(GameSocial::class);
    }

    public function featuredCategories()
    {
        return $this->belongsToMany(FeaturedCategory::class, 'featured_category_game')
            ->using(GameFeaturedCategory::class)
            ->withTimestamps();
    }
    public function reviews()
    {
        return $this->hasMany(GameReview::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeOwnedByRole($query, $user)
    {
        if (!$user) {
            return $query;
        }
        $user->loadMissing('roles');

        if ($user->hasRole(Role::ADMIN)) {
            return $query; // Admin sees all
        }

        if ($user->hasRole(Role::AUTHOR)) {
            return $query->where('created_by', $user->id);
        }

        if ($user->hasRole(Role::USER)) {
            return $query->where('user_created_games_user_id', $user->id);
        }

        return $query;
    }

    public function getAwardDisplayData(): array
    {
        $imageUrl = null;

        // 1. Look for the primary image in the loaded collection
        // 2. Fallback to the first available image if no primary exists
        $targetImage = $this->images->where('is_primary', true)->first() ?? $this->images->first();

        // Adjust 'url', 'path', or 'image' to exactly match your game_images table column
        $imagePath = $targetImage->image_path ?? null;

        if ($imagePath) {
            if (str_starts_with($imagePath, 'http')) {
                $imageUrl = $imagePath;
            } else {
                try {
                    $storage = app(\App\Services\Storage\S3StorageService::class);
                    $imageUrl = $storage->presignedDownloadUrl($imagePath, config('app.aws_temp_url_expires', 60));
                } catch (\Throwable $e) {
                    $imageUrl = null;
                }
            }
        }

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'slug' => null,
            'image' => $imageUrl,
        ];
    }
}
