<?php

namespace App\Http\Controllers\API;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Services\Search\Services\UnifiedSearchManager;
use App\Services\Search\Services\SuggestionManager;
use App\Helpers\ApiResponse;

class SearchController extends Controller
{
    public function search(Request $request, UnifiedSearchManager $searchManager)
    {
        $query = trim($request->get('q', ''));
        $locale = $request->get('locale', app()->getLocale());
        $limit = (int) $request->get('limit', 20);

        $results = $searchManager->search($query, $locale, $limit);

        return ApiResponse::success($results);
    }

    public function suggest(Request $request, SuggestionManager $suggestionManager)
    {
        $query = $request->get('q');
        $locale = $request->get('locale', app()->getLocale());

        return ApiResponse::success(
            $suggestionManager->suggest($query, $locale)
        );
    }
}
