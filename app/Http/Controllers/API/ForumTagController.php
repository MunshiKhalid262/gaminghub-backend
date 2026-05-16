<?php

namespace App\Http\Controllers\API;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\ForumTag;
use Illuminate\Http\Request;

class ForumTagController extends Controller
{
    /**
     * Suggest forum tags based on a query string.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function suggest(Request $request)
    {
        $request->validate([
            'q' => 'required|string|min:1|max:50',
        ]);

        $tags = ForumTag::query()
            ->where('is_active', true)
            ->where('name', 'like', '%' . $request->q . '%')
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'slug']);

        return ApiResponse::success($tags);
    }
}
