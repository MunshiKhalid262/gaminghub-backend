<?php

// database/seeders/EmailTemplateSeeder.php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

class EmailTemplateSeeder extends Seeder
{
    public function run(): void
    {
        // Use absolute URL for email template logo (must be publicly accessible)
        // Email clients need absolute URLs to fetch images
        $appUrl = config('app.url');
        $logoUrl = rtrim($appUrl, '/') . '/logo.png';
        $appName = 'Play Hub';

        $templates = [
            [
                'id' => (string) Str::uuid(),
                'name' => EmailTemplateConst::REGISTRATION_SUCESS,
                'subject' => 'Welcome to ' . $appName . '! Your OTP Code',
                'body' => $this->buildTemplate($logoUrl, $appName, 'Welcome {{name}}!', '
                    <p>Thank you for registering with <strong>' . $appName . '</strong>.</p>
                    <p>Your one-time password (OTP) is:</p>
                    <h2 style="color:#4CAF50">{{otp}}</h2>
                    <p>This code will expire in {{expiry}} minutes.</p>
                '),
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => EmailTemplateConst::FORGOT_PASSWORD,
                'subject' => $appName . ' - Password Reset OTP',
                'body' => $this->buildTemplate($logoUrl, $appName, 'Password Reset Request', '
                    <p>We received a request to reset your password.</p>
                    <p>Your OTP is:</p>
                    <h2 style="color:#FF5722">{{otp}}</h2>
                    <p>This code will expire in {{expiry}} minutes.</p>
                    <p>If you didn\'t request this, please ignore this email.</p>
                '),
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => EmailTemplateConst::EMAIL_VERIFICATION,
                'subject' => $appName . ' - Verify Your Email',
                'body' => $this->buildTemplate($logoUrl, $appName, 'Verify Your Email', '
                    <p>To complete your registration, please verify your email.</p>
                    <p>Your OTP is:</p>
                    <h2 style="color:#2196F3">{{otp}}</h2>
                    <p>This code will expire in {{expiry}} minutes.</p>
                '),
            ],
            [
                'id' => (string) Str::uuid(),
                'name' => EmailTemplateConst::TEAM_NOTIFICATION,
                'subject' => $appName . ' - Team Update: {{action}}',
                'body' => $this->buildTemplate($logoUrl, $appName, 'Team Update Notification', '
                    <p>Hello <strong>{{user_name}}</strong>,</p>
                    <p>This is to notify you about an update regarding the team <strong>{{team_name}}</strong>.</p>
                    <div style="background:#f9f9f9; padding:15px; border-left:4px solid #2196F3; margin:20px 0;">
                        <p style="margin:0; font-size:16px;"><strong>Action:</strong> {{action}}</p>
                    </div>
                    {{message}}
                    <p>If you have any questions or concerns, please contact the team administrator.</p>
                    <p style="margin-top:20px;">Thank you,<br><strong>' . $appName . ' Team</strong></p>
                '),
            ],
        ];

        foreach ($templates as $template) {
            EmailTemplate::updateOrCreate(['name' => $template['name']], $template);
        }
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
}
