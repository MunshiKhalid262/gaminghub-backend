<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\TournamentController;

/**
 * Admin tournament CRUD and related settings. Extends the shared API controller
 * but turns off public-app-only filters and tag recommendations on list endpoints.
 */
class AdminTournamentController extends TournamentController
{
    protected function shouldApplyPublicIndexVisibilityFilter(): bool
    {
        return false;
    }

    protected function shouldApplyPublicSoloListingVisibilityFilter(): bool
    {
        return false;
    }

    protected function shouldApplyTagRecommendationsToListing(): bool
    {
        return false;
    }
}
