<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Traits\{Translatable};

class Ad extends Model
{
    use HasUuid, HasFactory, Translatable;

    protected $fillable = [
        'title',
        'description',
        'type',
        'status',
        'media_url',
        'media_type',
        'redirect_url',
        'start_date',
        'end_date',
        'created_by',
        'ad_interval',
        'skip_interval',
        'impressions',
        'clicks',
        'cta_label',
        'position',
    ];

    protected $casts = [
        'status' => 'boolean',
        'ad_interval' => 'integer',
        'skip_interval' => 'integer',
        'impressions' => 'integer',
        'clicks' => 'integer',
    ];

    protected $translatable = ['title', 'description', 'media_url', 'cta_label'];

    /* ---------------- Relations ---------------- */

    public function mappings()
    {
        return $this->hasMany(AdMapping::class);
    }

    public function impressions()
    {
        return $this->hasMany(AdImpression::class);
    }

    /* ---------------- Scopes ---------------- */

    public function scopeActive($query)
    {
        return $query->where('status', true);
    }

    public function scopeBanner($query)
    {
        return $query->where('type', 'banner');
    }

    public function scopeInterstitial($query)
    {
        return $query->where('type', 'interstitial');
    }

    public function blogs()
    {
        return $this->belongsToMany(
            Blog::class,
            'ad_blog_mappings'
        )->withPivot(['position', 'priority']);
    }

    public function clicks()
    {
        return $this->hasMany(AdClick::class);
    }

    public function incrementMetric(string $field, int $by = 1, ?string $locale = null): void
    {
        if (!in_array($field, ['clicks', 'impressions'])) {
            throw new \InvalidArgumentException('Invalid metric');
        }

        $locale = $locale ?? 'en';
        $defaultLocale = config('translatable.default_locale', 'en');

        // Default language → main table
        if ($locale === $defaultLocale) {
            $this->newQuery()
                ->whereKey($this->id)
                ->increment($field, $by);
        }

        // Non-default → translations JSON
        $translation = $this->translations()->firstOrCreate([], ['literals' => []]);

        $literals = $translation->literals ?? [];
        $literals[$locale] = $literals[$locale] ?? [];

        $literals[$locale][$field] =
            ($literals[$locale][$field] ?? 0) + $by;

        $translation->update(['literals' => $literals]);
    }
}
