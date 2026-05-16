<?php

namespace App\Models;

use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\Pivot;

class GameFeaturedCategory extends Pivot
{
    use HasUuid;

    protected $table = 'featured_category_game';

    protected $fillable = [
        'id',
        'featured_category_id',
        'game_id',
    ];
}

