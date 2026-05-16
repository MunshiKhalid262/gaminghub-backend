<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AwardNominee extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'category_id',
        'reference_id',
        'vote_count',
        'is_winner',
    ];

    protected $casts = [
        'is_winner' => 'boolean',
        'vote_count' => 'integer',
    ];

    protected $appends = ['display_data'];

    public function reference()
    {
        return $this->morphTo();
    }

    public function getDisplayDataAttribute(): array
    {
        $reference = $this->reference;

        if (!$reference) {
            return [
                'id'          => null,
                'title'       => 'Unknown Nominee',
                'description' => null,
                'slug'        => null,
                'image'       => null,
            ];
        }

        if ($reference instanceof \App\Contracts\Nomineable) {

            // Apply translations ONLY if already eager loaded
            if (
                method_exists($reference, 'applyTranslations') &&
                $reference->relationLoaded('translations') &&
                $reference->translations
            ) {
                $reference->applyTranslations();
            }

            return $reference->getAwardDisplayData();
        }

        return [
            'id'          => null,
            'title'       => 'Invalid Nominee Type',
            'description' => null,
            'slug'        => null,
            'image'       => null,
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'category_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AwardVote::class, 'nominee_id');
    }
}
