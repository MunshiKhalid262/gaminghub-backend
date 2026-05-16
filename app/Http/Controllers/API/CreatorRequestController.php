<?php

namespace App\Http\Controllers\API;

use App\Constants\EmailTemplate as EmailTemplateConst;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\CreatorRequest;
use App\Services\Mail\MailerContract;
use Illuminate\Http\Request;

class CreatorRequestController extends Controller
{
    public function __construct(protected MailerContract $mailer)
    {
    }

    /**
     * Store a creator access request from the logged-in user.
     * POST /api/v1/app/creator-request
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'contact_email' => 'required|email|max:255',
        ]);

        $user = $request->user('sanctum');
        if (!$user) {
            return ApiResponse::error('Unauthenticated.', 401);
        }

        CreatorRequest::create([
            'user_id'       => $user->id,
            'contact_email' => $validated['contact_email'],
        ]);

        // Send confirmation email (best-effort)
        try {
            $this->mailer->send($validated['contact_email'], EmailTemplateConst::CREATOR_REQUEST_RECEIVED, [
                'user_name'     => $user->name ?? 'there',
                'contact_email' => $validated['contact_email'],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return ApiResponse::success(
            ['message' => 'Creator access request submitted.'],
            'Request submitted successfully.',
            201
        );
    }
}
