<?php

namespace App\Http\Middleware;

use App\Constants\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Helpers\ApiResponse;

class PodcastCreatorMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        // Eager load roles (optimization)
        if ($user && !$user->relationLoaded('roles')) {
            $user->load('roles');
        }

        if ($user && $user->hasRole(Role::PODCAST_CREATOR)) {
            return $next($request);
        }

        return ApiResponse::error(__('messages.access_denied_podcast_creator'), 403);
    }
}
