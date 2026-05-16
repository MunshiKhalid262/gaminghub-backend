<?php
// app/Interfaces/Taggable.php

namespace App\Interfaces;

use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * Interface for models that can be associated with tags.
 */
interface Taggable
{
    /**
     * Defines the polymorphic relationship to the Tag model.
     *
     * @return MorphToMany
     */
    public function tags(): MorphToMany;
}
