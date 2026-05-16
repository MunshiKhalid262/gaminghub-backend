<?php

namespace App\Http\Controllers\API\Admin;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AuthorRequest;
use App\Models\CreatorRequest;
use App\Models\Role as ModelsRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Events\NotifyCreatorRequestApproved;
use App\Events\NotifyCreatorRequestRejected;

class RoleRequestController extends Controller
{
    /**
     * List Requests (Author / Creator)
     */
    public function index(Request $request)
    {
        $type = $request->input('type'); // author | creator
        $perPage = min(max($request->integer('per_page', 10), 1), 100);

        if (!in_array($type, ['author', 'creator'])) {
            return ApiResponse::error('Type must be author or creator', 422);
        }

        $model = $type === 'author' ? AuthorRequest::class : CreatorRequest::class;

        $requests = $model::with('user')
            ->where('status', 'pending')
            ->latest()
            ->paginate($perPage);

        return ApiResponse::success($requests);
    }

    /**
     * Approve / Reject Request
     */
    public function action(Request $request, $id)
    {
        $request->validate([
            'type' => 'required|in:author,creator',
            'action' => 'required|in:approve,reject',
            'admin_note' => 'nullable|string'
        ]);

        try {
            DB::beginTransaction();

            $type = $request->type;

            $model = $type === 'author' ? AuthorRequest::class : CreatorRequest::class;
            $roleName = $type === 'author' ? Role::AUTHOR : Role::CREATOR;

            $roleRequest = $model::findOrFail($id);

            if ($roleRequest->status !== 'pending') {
                return ApiResponse::error('Request already processed', 400);
            }

            $user = User::findOrFail($roleRequest->user_id);
            $user->loadMissing('roles');

            if ($request->action === 'approve') {

                // Attach main role
                $roles = ModelsRole::whereIn('name', [$roleName, Role::INFLUENCER])->get();

                foreach ($roles as $role) {
                    if (!$user->hasRole($role->name)) {
                        $user->roles()->attach($role->id);
                    }
                }

                $roleRequest->update([
                    'status' => 'approved',
                    'approved_by' => auth('sanctum')->id(),
                    'approved_at' => now(),
                    'admin_note' => $request->admin_note
                ]);
                // trigger notification to user about approval

                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'blog.approved',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $roleRequest->user_id,
                    'data' => json_encode([
                        'message' => "Your request to become a {$roleName} has been approved!",
                        'request_id' => $roleRequest->id,
                        'role' => $roleName,
                        'status' => 'approved'
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($type === 'creator') {
                    event(new NotifyCreatorRequestApproved($user->id, $roleRequest));
                }
            } else {

                // detach main role if exists
                $roles = ModelsRole::whereIn('name', [$roleName, Role::INFLUENCER])->get();

                foreach ($roles as $role) {
                    if ($user->hasRole($role->name)) {
                        $user->roles()->detach($role->id);
                    }
                }

                $roleRequest->update([
                    'status' => 'rejected',
                    'approved_by' => auth('sanctum')->id(),
                    'approved_at' => now(),
                    'admin_note' => $request->admin_note
                ]);

                // trigger notification to user about rejection

                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'blog.rejected',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $roleRequest->user_id,
                    'data' => json_encode([
                        'message' => "Your request to become a {$roleName} has been rejected.",
                        'request_id' => $roleRequest->id,
                        'role' => $roleName,
                        'status' => 'rejected'
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($type === 'creator') {
                    event(new NotifyCreatorRequestRejected($user->id, $roleRequest));
                }
            }

            DB::commit();

            return ApiResponse::success([], 'Request processed successfully');
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . ": Role request action failed", [
                'type' => $request->type,
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Something went wrong', 500);
        }
    }
}
