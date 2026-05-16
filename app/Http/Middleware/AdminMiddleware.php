<?php

namespace App\Http\Middleware;

use App\Constants\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Helpers\ApiResponse;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        // Optimization: Eager load roles if not loaded
        if ($user && !$user->relationLoaded('roles')) {
            $user->load('roles');
        }

        if ($user && $user->hasRole(Role::SUPER_ADMIN)) {
            return $next($request);
        }

        return ApiResponse::error(__('messages.access_denied_admin'), 403);
    }
}
