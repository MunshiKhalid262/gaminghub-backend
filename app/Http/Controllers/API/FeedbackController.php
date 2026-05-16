<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Feedback;
use App\Helpers\ApiResponse;

class FeedbackController extends Controller
{
    public function store(Request $request)
    {
        try {
            $request->validate([
                'type' => 'required|in:general,bug,feature,content',
                'message' => 'required|string|max:2000',
                'email' => 'nullable|email',
                'user_id' => 'nullable|exists:users,id',
            ]);

            $authUser = $request->user('sanctum');

            $feedback = Feedback::create([
                'type' => $request->type,
                'message' => $request->message,
                'email' => $request->email ?? $authUser?->email,
                'user_id' => $authUser?->id ?? $request->user_id,
            ]);

            return ApiResponse::success($feedback, 'Feedback submitted successfully');

        } catch (\Exception $e) {
            return ApiResponse::error($e->getMessage(), 500);
        }
    }
}
