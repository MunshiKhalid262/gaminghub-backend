<?php
// app/Services/TagService.php

namespace App\Services;

use App\Interfaces\Taggable; // Import the interface
use App\Models\Tag;

class TagService
{
    /**
     * Find, create, and sync tags for any Taggable model.
     *
     * @param Taggable $model The model instance (e.g., Game, Tournament).
     * @param array|null $tagNames An array of tag names from the request.
     * @return void
     */
    public function syncTags(Taggable $model, ?array $tagNames): void
    {
        // If the tags array is null or empty, we detach all existing tags from the model.
        if (empty($tagNames)) {
            $model->tags()->sync([]); // Pass an empty array to sync() to remove all associations.
            return;
        }

        $tagIds = [];
        foreach ($tagNames as $tagName) {
            // Use firstOrCreate to find a tag by its name or create it if it doesn't exist.
            // This prevents duplicate tags in your 'tags' table and is very efficient.
            $tag = Tag::firstOrCreate(
                ['name' => trim($tagName)] // Trim whitespace to avoid duplicate tags like "Action " vs "Action"
            );
            $tagIds[] = $tag->id;
        }

        // Sync the relationships. Laravel's sync() method is perfect for this:
        // 1. It attaches any new tag IDs that are not already associated.
        // 2. It detaches any associated tag IDs that are not in the new $tagIds array.
        // 3. It leaves any existing, correct associations untouched.
        $model->tags()->sync($tagIds);
    }
}
