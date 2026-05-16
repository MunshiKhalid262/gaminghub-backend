<?php

namespace App\Http\Controllers\API\Admin;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AuthorRequest;
use App\Models\Role as ModelsRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Events\NotifyAuthorRequestApproved;
use App\Events\NotifyAuthorRequestRejected;
use Illuminate\Support\Str;

class AuthorController extends Controller
{
    // Author requests
    public function index(Request $request)
    {
        $requests = AuthorRequest::with('user')
            ->where('status', 'pending')
            ->latest()
            ->paginate($request->get('per_page', 10));

        return ApiResponse::success($requests);
    }

    public function action(Request $request, $id)
    {
        $request->validate([
            'action' => 'required|in:approve,reject',
            'admin_note' => 'nullable|string'
        ]);

        try {

            DB::beginTransaction();

            $authorRequest = AuthorRequest::findOrFail($id);

            if ($authorRequest->status !== 'pending') {
                return ApiResponse::error('Request already processed', 400);
            }

            $user = User::findOrFail($authorRequest->user_id);
            $user->loadMissing('roles');

            if ($request->action === 'approve') {

                $role = ModelsRole::where('name', Role::AUTHOR)->first();

                if ($role && !$user->hasRole($role->name)) {
                    $user->roles()->attach($role->id);
                }
                $user->save();

                $authorRequest->update([
                    'status' => 'approved',
                    'approved_by' => auth('sanctum')->id(),
                    'approved_at' => now(),
                    'admin_note' => $request->admin_note
                ]);

                // Store notification
                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'author.request.approved',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $authorRequest->user_id,
                    'data' => json_encode([
                        'message' => 'Your author request has been approved!',
                        'request_id' => $authorRequest->id,
                        'role' => Role::AUTHOR,
                        'status' => 'approved'
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Realtime notification
                event(new NotifyAuthorRequestApproved($user->id, $authorRequest));
            } else {

                $authorRequest->update([
                    'status' => 'rejected',
                    'approved_by' => auth('sanctum')->id(),
                    'approved_at' => now(),
                    'admin_note' => $request->admin_note
                ]);

                // Store notification
                DB::table('notifications')->insert([
                    'id' => Str::uuid(),
                    'type' => 'author.request.rejected',
                    'notifiable_type' => \App\Models\User::class,
                    'notifiable_id' => $authorRequest->user_id,
                    'data' => json_encode([
                        'message' => 'Your author request has been rejected.',
                        'request_id' => $authorRequest->id,
                        'role' => Role::AUTHOR,
                        'status' => 'rejected'
                    ]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Realtime notification
                event(new NotifyAuthorRequestRejected($user->id, $authorRequest));
            }

            DB::commit();

            return ApiResponse::success([], 'Request processed successfully');
        } catch (\Throwable $e) {

            DB::rollBack();

            Log::error(__METHOD__ . ": Author request approval failed", [
                'error' => $e->getMessage()
            ]);

            return ApiResponse::error('Something went wrong', 500);
        }
    }
}
