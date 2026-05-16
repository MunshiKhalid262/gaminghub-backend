<?php

namespace App\Http\Middleware;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        if ($user) {
            // Optimization: Load roles relationship if not already loaded
            $user->loadMissing('roles');

            // New logic: Check if user has ANY of the required roles in the pivot table
            $allowedRoles = [Role::USER, Role::INFLUENCER, Role::AUTHOR, Role::CREATOR];

            if ($user->hasAnyRole($allowedRoles)) {
                return $next($request);
            }
        }

        return ApiResponse::error(__('messages.access_denied_user'), 403);
    }
}
