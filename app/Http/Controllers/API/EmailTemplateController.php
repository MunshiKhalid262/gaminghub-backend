<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\EmailTemplate;
use App\Services\Mail\MailerContract;
use App\Services\Mail\TemplateRenderer;
use App\Services\TranslationService;
use Illuminate\Support\Facades\Validator;
use App\Helpers\{ApiResponse, TranslationHelper};
use Illuminate\Support\Facades\Log;

class EmailTemplateController extends Controller
{
    protected MailerContract $mailer;
    protected TemplateRenderer $renderer;
    protected TranslationService $translationService;

    public function __construct(MailerContract $mailer, TemplateRenderer $renderer, TranslationService $translationService)
    {
        $this->mailer = $mailer;
        $this->renderer = $renderer;
        $this->translationService = $translationService;
    }

    /**
     * Fetch email templates with pagination
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 10); // default 10
            $page = $request->get('page', 1);

            $query = EmailTemplate::query()->with('translations');

            // Optional: search filter
            if ($request->has('search') && $request->search !== '') {
                $query->where('subject', 'like', '%' . $request->search . '%')
                    ->orWhere('body', 'like', '%' . $request->search . '%');
            }

            $templates = $query->paginate($perPage, ['*'], 'page', $page);
            $templates = TranslationHelper::applyTranslations($templates);

            return ApiResponse::success($templates, $this->translationService->getTranslationForApiResponse('templates_fetched', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Template fetch error.", [
                'error' => $e->getMessage(),
            ]);
            return ApiResponse::error($e->getMessage(), 500);
        }
    }


    /**
     * Update email template (subject + body)
     */
    public function update(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Email Template update process started...", ['template_id' => $id]);
        try {
            $validator = Validator::make($request->all(), [
                'subject' => 'sometimes|string|max:255',
                'body' => 'sometimes|string',
            ]);

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for email template update.", ['errors' => $validator->errors()]);
                return ApiResponse::error($validator->errors(), 422);
            }
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            $template = EmailTemplate::findOrFail($id);
            $template->update($request->only(['subject', 'body']));
            // 🔄 Update translations using only fields from config/translatable.php
            TranslationHelper::updateLiteralsFromConfig($template, $request);
            Log::info(__METHOD__ . "(" . __LINE__ . "): Template updated successfully.", ['template_id' => $id]);

            return ApiResponse::success($template, $this->translationService->getTranslationForApiResponse('template_updated', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Template update error.", [
                'error' => $e->getMessage(),
                'template_id' => $id
            ]);
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

    /**
     * Send a test email with the selected template
     */
    public function sendTest(Request $request, $id)
    {
        Log::info(__METHOD__ . "(" . __LINE__ . "): Test email sending process started...", ['template_id' => $id]);
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                Log::warning(__METHOD__ . "(" . __LINE__ . "): Validation failed for test email send.", [
                    'errors' => $validator->errors()
                ]);
                return ApiResponse::error($validator->errors(), 422);
            }
            Log::debug(__METHOD__ . "(" . __LINE__ . "): Validation successful.");

            // fetch template so we can get its "name"
            $template = EmailTemplate::with('translations')->findOrFail($id);
            $template = TranslationHelper::applyToModels($template);

            // Sample placeholders
            $placeholders = [
                'app_name' => config('app.name', 'Play Hub'),
                'otp' => rand(100000, 999999),
                'name' => 'Test User',
                'expiry' => env('OTP_EXPIRATION', 15),
            ];

            // Send using template "name" (not subject/body)
            $this->mailer->send(
                $request->email,
                $template->name,     // important: use the DB template name/slug
                $placeholders
            );

            Log::info(__METHOD__ . "(" . __LINE__ . "): Test email sent successfully.", [
                'template_id' => $id,
                'to_email' => $request->email
            ]);

            return ApiResponse::success(null, $this->translationService->getTranslationForApiResponse('test_email_sent', 'messages'));
        } catch (\Throwable $e) {
            Log::error(__METHOD__ . "(" . __LINE__ . "): Test email send error.", [
                'error' => $e->getMessage(),
                'template_id' => $id
            ]);
            return ApiResponse::error($e->getMessage(), 500);
        }
    }

}
