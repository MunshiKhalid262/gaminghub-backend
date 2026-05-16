<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

return new class extends Migration
{
    public function up(): void
    {
        $appUrl = config('app.url');
        $logoUrl = rtrim($appUrl, '/') . '/images/logo.png';
        $appName = config('app.name', 'Realorvirtual');

        $template = [
            'id' => (string) Str::uuid(),
            'name' => EmailTemplateConst::AUTHOR_INVITATION,
            'subject' => $appName . ' - Verify Your Author Account',
            'body' => $this->buildTemplate(
                $logoUrl,
                $appName,
                'Welcome to ' . $appName . ' – Author Account Activation',
                '
                <p>Hello <strong>{{name}}</strong>,</p>

                <p>You have been invited to join <strong>' . $appName . '</strong> as an <strong>Author</strong>.</p>

                <p>Please verify your email address by clicking the button below:</p>

                <p style="text-align:center; margin:30px 0;">
                    <a href="{{verification_link}}" 
                       style="background-color:#4CAF50;
                              color:#ffffff;
                              padding:12px 25px;
                              text-decoration:none;
                              border-radius:5px;
                              display:inline-block;
                              font-weight:bold;">
                       Verify Email
                    </a>
                </p>

                <p>If the button does not work, copy and paste the following link into your browser:</p>
                <p style="word-break:break-all; font-size:13px; color:#555;">
                    {{verification_link}}
                </p>

                <p>After verifying your email, you will be redirected to create your password and access the Author Panel.</p>

                <p>If you did not expect this invitation, you may safely ignore this email.</p>
                '
            ),
            'is_active' => true,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        EmailTemplate::updateOrCreate(
            ['name' => EmailTemplateConst::AUTHOR_INVITATION],
            $template
        );
    }

    public function down(): void
    {
        EmailTemplate::where('name', EmailTemplateConst::AUTHOR_INVITATION)->delete();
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
                <p style="margin-top:30px; font-size:12px; color:#888;">This is an automated message from {$appName}. Please do not reply.</p>
            </td>
            </tr>
        </table>
        </body>
        </html>
        HTML;
    }
};
