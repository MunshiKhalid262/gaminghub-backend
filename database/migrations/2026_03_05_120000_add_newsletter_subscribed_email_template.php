<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

return new class extends Migration
{
    public function up(): void
    {
        $appUrl = rtrim(config('app.url'), '/');
        $logoUrl = $appUrl . '/logo.png';
        $appName = config('app.name', 'Play Hub');

        $body = $this->buildTemplate(
            $logoUrl,
            $appName,
            'You have successfully subscribed',
            '
            <p>Thank you for subscribing to our newsletter.</p>
            <p>You will receive updates and news from <strong>' . $appName . '</strong>.</p>
            <p style="margin-top:24px; font-size:13px; color:#666;">
                If you no longer wish to receive these emails, you can
                <a href="{{unsubscribe_url}}" style="color:#2196F3; text-decoration:underline;">unsubscribe here</a>.
            </p>
            '
        );

        $template = [
            'id' => (string) Str::uuid(),
            'name' => EmailTemplateConst::NEWSLETTER_SUBSCRIBED,
            'subject' => $appName . ' - You have successfully subscribed to our newsletter',
            'body' => $body,
            'is_active' => true,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        EmailTemplate::updateOrCreate(
            ['name' => EmailTemplateConst::NEWSLETTER_SUBSCRIBED],
            $template
        );
    }

    public function down(): void
    {
        EmailTemplate::where('name', EmailTemplateConst::NEWSLETTER_SUBSCRIBED)->delete();
    }

    private function buildTemplate(string $logoUrl, string $appName, string $title, string $content): string
    {
        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
        <meta charset="UTF-8">
        <title>{$appName}</title>
        </head>
        <body style="font-family: Arial, sans-serif; background-color:#f4f4f4; padding:20px;">
        <table align="center" width="600" style="background:#ffffff; border-radius:8px; overflow:hidden; box-shadow:0 0 10px rgba(0,0,0,0.1);">
            <tr>
            <td style="background:#222; padding:20px; text-align:center;">
                <img src="{$logoUrl}" alt="{$appName} Logo" style="height:50px;">
            </td>
            </tr>
            <tr>
            <td style="padding:30px;">
                <h1 style="color:#333; font-size:22px; margin-bottom:20px;">{$title}</h1>
                {$content}
                <p style="margin-top:30px; font-size:12px; color:#888;">
                    This is an automated message from {$appName}. Please do not reply.
                </p>
            </td>
            </tr>
        </table>
        </body>
        </html>
        HTML;
    }
};
