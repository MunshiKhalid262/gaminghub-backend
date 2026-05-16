<?php

namespace App\Http\Controllers\API;

use App\Constants\Role;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AuthorRequest;
use App\Models\CreatorRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RoleRequestController extends Controller
{
    /**
     * Request Author Role
     */
    public function requestAuthor(Request $request)
    {
        try {
            $user = $request->user('sanctum');
            $user->loadMissing('roles');

            if ($user->hasRole(Role::AUTHOR)) {
                return ApiResponse::error('User is already an Author', 400);
            }

            $existingRequest = AuthorRequest::where('user_id', $user->id)
                ->where('status', 'pending')
                ->first();

            if ($existingRequest) {
                return ApiResponse::error('Request already submitted', 400);
            }

            $requestEntry = AuthorRequest::create([
                'id'      => (string) Str::uuid(),
                'user_id' => $user->id,
                'status'  => 'pending'
            ]);

            return ApiResponse::success(
                $requestEntry,
                __('messages.author_request_submitted'),
            );
        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ": Author request failed", [
                'user_id' => optional($request->user('sanctum'))->id,
                'error'   => $e->getMessage()
            ]);

            return ApiResponse::error('Something went wrong', 500);
        }
    }

    /**
     * Request Creator Role
     */
    public function requestCreator(Request $request)
    {
        try {
            $user = $request->user('sanctum');
            $user->loadMissing('roles');

            if ($user->hasRole(Role::CREATOR)) {
                return ApiResponse::error('User is already a Creator', 400);
            }

            $existingRequest = CreatorRequest::where('user_id', $user->id)
                ->where('status', 'pending')
                ->first();

            if ($existingRequest) {
                return ApiResponse::error('Request already submitted', 400);
            }

            $requestEntry = CreatorRequest::create([
                'id'      => (string) Str::uuid(),
                'user_id' => $user->id,
                'status'  => 'pending'
            ]);

            return ApiResponse::success(
                $requestEntry,
                __('messages.creator_request_submitted'),
            );
        } catch (\Throwable $e) {

            Log::error(__METHOD__ . ": Creator request failed", [
                'user_id' => optional($request->user('sanctum'))->id,
                'error'   => $e->getMessage()
            ]);

            return ApiResponse::error('Something went wrong', 500);
        }
    }
}
