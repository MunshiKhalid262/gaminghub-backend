<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictGuestActions
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        // Allow non-authenticated or normal users
        if (!$user || !$user->is_guest) {
            return $next($request);
        }

        $method = $request->method();
        $path = $request->path();

        // Allowed POST routes for guest users
        $allowedPostRoutes = [
            'api/v1/app/logout', // Logout
        ];

        // Restricted GET routes for guest users
        $restrictedGetRoutes = [
            'api/v1/app/content-items/me/list',
            // Add more restricted GET routes here
        ];

        // ✅ 1. Allow specific POST routes
        if ($method === 'POST' && $this->pathMatches($path, $allowedPostRoutes)) {
            return $next($request);
        }

        // ✅ 2. Allow GET routes except restricted ones
        if ($method === 'GET' && !$this->pathMatches($path, $restrictedGetRoutes)) {
            return $next($request);
        }

        return response()->json([
            'error' => 'guest_not_allowed',
            'message' => 'Guest users cannot perform this action.',
        ], 403);
    }

    /**
     * Helper to check if current path matches any pattern
     */
    private function pathMatches($path, $patterns)
    {
        foreach ($patterns as $pattern) {
            if (request()->is($pattern)) {
                return true;
            }
        }
        return false;
    }
}
