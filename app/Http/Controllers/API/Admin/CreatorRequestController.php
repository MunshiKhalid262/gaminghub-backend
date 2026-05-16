<?php

namespace App\Http\Controllers\API\Admin;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\CreatorRequest;
use Illuminate\Http\Request;

class CreatorRequestController extends Controller
{
    /**
     * List creator requests (paginated). For table: email + action (View user).
     * GET /api/v1/admin/creator-requests?page=1&per_page=15
     */
    public function index(Request $request)
    {
        $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page'     => 'sometimes|integer|min:1',
            'search'   => 'sometimes|string|max:255',
        ]);

        $perPage = $request->get('per_page', 15);
        $query = CreatorRequest::query();

        // Search by contact email (table search input)
        if ($request->filled('search')) {
            $s = trim((string) $request->get('search'));
            $query->where('contact_email', 'like', '%' . $s . '%');
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $items = $paginator->getCollection()->map(function (CreatorRequest $row) {
            return [
                'id'             => $row->id,
                'contact_email'  => $row->contact_email,
                'user_id'        => $row->user_id,
                'created_at'     => $row->created_at?->toIso8601String(),
            ];
        });

        return ApiResponse::success([
            'data'         => $items,
            'pagination'   => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Get one creator request with user details (for "View user" modal).
     * GET /api/v1/admin/creator-requests/{id}
     */
    public function show(string $id)
    {
        $request = CreatorRequest::with('user')->find($id);
        if (!$request) {
            return ApiResponse::error('Creator request not found.', 404);
        }

        $user = $request->user;
        return ApiResponse::success([
            'id'             => $request->id,
            'contact_email'  => $request->contact_email,
            'created_at'     => $request->created_at?->toIso8601String(),
            'user'           => $user ? [
                'id'     => $user->id,
                'name'   => $user->name,
                'email'  => $user->email,
                'role'   => $user->role,
                'avatar' => $user->avatar ?? null,
                'status' => $user->status ?? null,
            ] : null,
        ]);
    }
}
