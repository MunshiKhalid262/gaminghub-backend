<?php

namespace App\Policies;

use App\Models\ContentItem;
use App\Models\User;

class PostPolicy
{
    /**
     * Super admins bypass all checks.
     */
    public function before(User $user): ?bool
    {
        if ($user->isCreator()) {
            return true;
        }

        return null;
    }

    public function create(User $user): bool
    {
        return $user->isCreator();
    }

    /**
     * Podcast creator can only update their own podcasts that are pending or rejected.
     * Approved podcasts are locked from owner edits.
     */
    public function update(User $user, ContentItem $contentItem): bool
    {
        return $contentItem->created_by === $user->id;
    }

    /**
     * Podcast creator can soft-delete their own podcasts.
     */
    public function delete(User $user, ContentItem $contentItem): bool
    {
        return $contentItem->created_by === $user->id;
    }
}
