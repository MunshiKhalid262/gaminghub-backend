<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\HasUuid;
use App\Models\Traits\{Translatable, Taggable};
use App\Interfaces\Taggable as TaggableInterface;
use App\Constants\TournamentStatus as TournamentStatusConstant;
use \App\Contracts\Nomineable;

class Tournament extends Model implements TaggableInterface, Nomineable
{
    use HasFactory, HasUuid, SoftDeletes, Translatable, Taggable;

    protected $fillable = [
        'game_id',
        'name',
        'tournament_status_id',
        'start_date',
        'end_date',
        'registration_start_date',
        'registration_end_date',
        'currency',
        'alias',
        'thumbnail',
        'team_size',
        'max_teams',
        'prize',
        'prize_summary',
        'description',
        'format',
        'tournament_link',
        'stream_type',
        'stream_link',
        'organizer_name',
        'organizer_email',
        'organizer_description',
        'organizer_avatar',
        'tagline',
        'list_view',
        'detail_view',
        'like',
        'is_for_teams',
        'is_free',
        'entry_fee',
        'tournament_reward_type_id',
        'is_re_entry_allowed',
        'is_entry_limited',
        'deadline',
    ];

    protected $translatable = [
        'name',
        'alias',
        'description',
        'thumbnail',
        'prize',
        'prize_summary',
        'description',
        'format',
        'organizer_name',
        'organizer_description',
        'tagline',
    ];

    protected $casts = [
        'is_for_teams' => 'boolean',
        'is_free' => 'boolean',
        'entry_fee' => 'decimal:2',
        'is_re_entry_allowed' => 'boolean',
        'is_entry_limited' => 'boolean',
        'start_date' => 'date',
        'end_date' => 'date',
        'registration_start_date' => 'date',
        'registration_end_date' => 'date',
    ];

    // Relationships
    public function game()
    {
        return $this->belongsTo(Game::class);
    }

    public function images()
    {
        return $this->hasMany(TournamentImage::class);
    }

    public function rules()
    {
        return $this->hasMany(TournamentRule::class);
    }

    public function categories()
    {
        return $this->belongsToMany(TournamentBracketType::class, 'tournament_categories')
            ->withTimestamps();
    }


    public function registrationSteps()
    {
        return $this->hasMany(TournamentRegistrationStep::class)->orderBy('order');
    }

    public function formats()
    {
        return $this->hasMany(TournamentFormat::class)->orderBy('order');
    }

    public function faqs()
    {
        return $this->hasMany(TournamentFaq::class);
    }

    public function prizeBreakups()
    {
        return $this->hasMany(TournamentPrizeBreakup::class)->orderBy('place');
    }

    public function tournament_status()
    {
        return $this->belongsTo(TournamentStatus::class);
    }

    public function rewardType()
    {
        return $this->belongsTo(TournamentRewardType::class, 'tournament_reward_type_id');
    }

    /**
     * Get the users who follow this tournament
     */
    public function followers()
    {
        return $this->belongsToMany(User::class, 'tournament_follows', 'tournament_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * Calculate tournament status based on dates
     *
     * Logic:
     * - if now > end_date → Completed
     * - else if now >= start_date → Live
     * - else if now >= reg_end_date → Registration Closed
     * - else if registration_start_date exists and now < reg_start_date → Coming Soon
     * - else if within registration window (reg_start <= now < reg_end) → Registration Open
     * - else if start_date exists and now < start_date → Coming Soon (reg closed, tournament not started)
     * - else if tournament has dates set (end_date or reg_end_date) → Coming Soon
     * - else → Registration Open
     *
     * @return string
     */
    public function getCalculatedStatus(): string
    {
        $now = now();

        $dates = [
            'start_date' => $this->start_date ? $this->start_date->toDateTimeString() : null,
            'end_date' => $this->end_date ? $this->end_date->toDateTimeString() : null,
            'registration_start_date' => $this->registration_start_date ? $this->registration_start_date->toDateTimeString() : null,
            'registration_end_date' => $this->registration_end_date ? $this->registration_end_date->toDateTimeString() : null,
            'now' => $now->toDateTimeString(),
        ];
        \Log::debug('Tournament Dates: ' . json_encode($dates));

        // 1. Check if tournament has ended
        if ($this->end_date && $now->gt($this->end_date)) {
            return TournamentStatusConstant::COMPLETED;
        }

        // 2. Check if tournament has started (is currently live)
        if ($this->start_date && $now->gte($this->start_date)) {
            return TournamentStatusConstant::LIVE;
        }

        // 3. Check if registration has closed
        if ($this->registration_end_date && $now->gte($this->registration_end_date)) {
            return TournamentStatusConstant::REGISTRATION_CLOSED;
        }

        // 4. Check if registration hasn't started yet (Coming Soon)
        if ($this->registration_start_date && $now->lt($this->registration_start_date)) {
            return TournamentStatusConstant::COMING_SOON;
        }

        // 5. Within registration window (reg_start <= now < reg_end) → Registration Open
        if (
            $this->registration_start_date && $this->registration_end_date
            && $now->gte($this->registration_start_date) && $now->lt($this->registration_end_date)
        ) {
            return TournamentStatusConstant::REGISTRATION_OPEN;
        }

        // 6. Registration end only (no start): before reg_end → Registration Open
        if ($this->registration_end_date && $now->lt($this->registration_end_date)) {
            return TournamentStatusConstant::REGISTRATION_OPEN;
        }

        // 7. Start in future, reg closed or no window → Coming Soon
        if ($this->start_date && $now->lt($this->start_date)) {
            return TournamentStatusConstant::COMING_SOON;
        }

        // 8. Have dates but not in any above → Coming Soon
        if ($this->end_date || $this->registration_end_date) {
            return TournamentStatusConstant::COMING_SOON;
        }

        return TournamentStatusConstant::REGISTRATION_OPEN;
    }

    protected static function booted()
    {
        static::deleting(function ($tournament) {
            if ($tournament->isForceDeleting()) {
                $tournament->images()->forceDelete();
                $tournament->rules()->forceDelete();
                $tournament->registrationSteps()->forceDelete();
                $tournament->formats()->forceDelete();
            } else {
                $tournament->images()->delete();
                $tournament->rules()->delete();
                $tournament->registrationSteps()->delete();
                $tournament->formats()->delete();
            }
        });
    }

    public function getAwardDisplayData(): array
    {
        if (method_exists($this, 'translations') && !$this->relationLoaded('translations')) {
            $this->load('translations');
        }

        if (method_exists($this, 'applyTranslations')) {
            $this->applyTranslations();
        }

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
            'title' => $this->name,
            'description' => $this->tagline,
            'slug' => null,
            'image' => $imageUrl,
        ];
    }
}
