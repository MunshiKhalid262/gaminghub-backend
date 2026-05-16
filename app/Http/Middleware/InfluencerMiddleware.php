<?php

namespace App\Http\Middleware;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InfluencerMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        // Optimization: Eager load roles if not loaded
        if ($user && !$user->relationLoaded('roles')) {
            $user->load('roles');
        }

        if ($user && $user->hasRole(Role::INFLUENCER)) {
            return $next($request);
        }

        return ApiResponse::error(__('messages.access_denied_influencer'), 403);
    }
}
