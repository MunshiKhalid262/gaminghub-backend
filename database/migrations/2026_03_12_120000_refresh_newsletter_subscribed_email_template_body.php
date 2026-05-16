<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

return new class extends Migration
{
    /**
     * Refresh newsletter_subscribed email template body from HTML file
     * (e.g. after editing html-mailTemplates/NewsletterSubscribedTemplate.html).
     */
    public function up(): void
    {
        $templatePath = base_path('html-mailTemplates/NewsletterSubscribedTemplate.html');
        if (!is_file($templatePath)) {
            return;
        }

        $body = file_get_contents($templatePath);

        EmailTemplate::where('name', EmailTemplateConst::NEWSLETTER_SUBSCRIBED)
            ->update([
                'body'       => $body,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // No rollback: body stays as-is.
    }
};
