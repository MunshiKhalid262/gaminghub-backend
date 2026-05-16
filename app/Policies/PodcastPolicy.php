<?php

namespace App\Policies;

use App\Models\Podcast;
use App\Models\User;

class PodcastPolicy
{
    /**
     * Super admins bypass all checks.
     */
    public function before(User $user): ?bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    /**
     * Podcast creator can only update their own podcasts that are pending or rejected.
     * Approved podcasts are locked from owner edits.
     */
    public function update(User $user, Podcast $podcast): bool
    {
        return $podcast->created_by === $user->id
            && $podcast->status !== Podcast::STATUS_APPROVED;
    }

    /**
     * Podcast creator can soft-delete their own podcasts.
     */
    public function delete(User $user, Podcast $podcast): bool
    {
        return $podcast->created_by === $user->id;
    }
}
