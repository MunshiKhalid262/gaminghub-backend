<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Constants\EmailTemplate as EmailTemplateConst;
use App\Helpers\ApiResponse;
use App\Models\NewsletterSubscriber;
use App\Services\Mail\MailerContract;
use Illuminate\Http\Request;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NewsletterController extends Controller
{
    public function __construct(protected MailerContract $mailer)
    {
    }

    /**
     * Subscribe a new email to the newsletter (public, no auth).
     * POST /api/v1/app/newsletter/subscribe
     */
    public function subscribe(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($request->email));

        $existing = NewsletterSubscriber::where('email', $email)->first();

        if ($existing) {
            if ($existing->isActive()) {
                return ApiResponse::error(
                    'This email is already subscribed to the newsletter.',
                    409
                );
            }
            $existing->update([
                'status' => NewsletterSubscriber::STATUS_ACTIVE,
                'subscribed_at' => now(),
                'unsubscribed_at' => null,
            ]);
            $this->sendSubscribedEmail($email);
            return ApiResponse::success(
                ['message' => 'Re-subscribed successfully.'],
                'Re-subscribed successfully.'
            );
        }

        try {
            NewsletterSubscriber::create([
                'email' => $email,
                'status' => NewsletterSubscriber::STATUS_ACTIVE,
                'subscribed_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return ApiResponse::error(
                'This email is already subscribed to the newsletter.',
                409
            );
        }

        $this->sendSubscribedEmail($email);

        return ApiResponse::success(
            ['message' => 'Subscribed successfully.'],
            'Subscribed successfully.'
        );
    }

    /**
     * One-click unsubscribe from link in email (signed URL). GET /api/v1/app/newsletter/unsubscribe?email=...&signature=...&expires=...
     */
    public function unsubscribeByLink(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($request->email));
        $subscriber = NewsletterSubscriber::where('email', $email)->first();

        if (!$subscriber) {
            return $this->unsubscribePageResponse('Email not found in newsletter list.', false, 404);
        }

        if ($subscriber->isUnsubscribed()) {
            return $this->unsubscribePageResponse('You were already unsubscribed.', true);
        }

        $subscriber->update([
            'status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ]);

        return $this->unsubscribePageResponse('You have been unsubscribed successfully.');
    }

    private function unsubscribePageResponse(string $message, bool $success = true, int $status = 200)
    {
        $title = $success ? 'Unsubscribed' : 'Error';
        $color = $success ? '#4CAF50' : '#f44336';
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . $title . '</title></head><body style="font-family:Arial,sans-serif;background:#f4f4f4;padding:40px;text-align:center;"><div style="max-width:400px;margin:0 auto;background:#fff;padding:30px;border-radius:8px;box-shadow:0 0 10px rgba(0,0,0,0.1);"><h2 style="color:' . $color . ';">' . htmlspecialchars($title) . '</h2><p style="color:#333;">' . htmlspecialchars($message) . '</p></div></body></html>';
        return response($html, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    }

    private function sendSubscribedEmail(string $email): void
    {
        $unsubscribeUrl = URL::temporarySignedRoute(
            'newsletter.unsubscribe',
            now()->addYears(1),
            ['email' => $email]
        );

        try {
            $this->mailer->send($email, EmailTemplateConst::NEWSLETTER_SUBSCRIBED, [
                'email' => $email,
                'unsubscribe_url' => $unsubscribeUrl,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Unsubscribe an email from the newsletter (public, no auth).
     * POST /api/v1/app/newsletter/unsubscribe
     */
    public function unsubscribe(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $email = strtolower(trim($request->email));

        $subscriber = NewsletterSubscriber::where('email', $email)->first();

        if (!$subscriber) {
            return ApiResponse::error('Email not found in newsletter list.', 404);
        }

        if ($subscriber->isUnsubscribed()) {
            return ApiResponse::success(
                ['message' => 'Already unsubscribed.'],
                'Already unsubscribed.'
            );
        }

        $subscriber->update([
            'status' => NewsletterSubscriber::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ]);

        return ApiResponse::success(
            ['message' => 'Unsubscribed successfully.'],
            'Unsubscribed successfully.'
        );
    }

    /**
     * Export all active newsletter subscribers as CSV for marketing campaigns (admin only).
     * GET /api/v1/admin/newsletter/export
     */
    public function exportCsv(): StreamedResponse
    {
        $filename = 'newsletter-subscribers-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['id', 'email', 'status', 'subscribed_at', 'unsubscribed_at']);

            NewsletterSubscriber::where('status', NewsletterSubscriber::STATUS_ACTIVE)
                ->orderBy('subscribed_at')
                ->cursor()
                ->each(function (NewsletterSubscriber $row) use ($handle) {
                    fputcsv($handle, [
                        $row->id,
                        $row->email,
                        $row->status,
                        $row->subscribed_at?->format('c'),
                        $row->unsubscribed_at?->format('c'),
                    ]);
                });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}
