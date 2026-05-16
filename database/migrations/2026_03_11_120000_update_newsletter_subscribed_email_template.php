<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;
use App\Models\EmailTemplate;
use App\Constants\EmailTemplate as EmailTemplateConst;

return new class extends Migration
{
    public function up(): void
    {
        $appName = config('app.name', 'Realorvirtual');

        $templatePath = base_path('html-mailTemplates/NewsletterSubscribedTemplate.html');
        $body = is_file($templatePath) ? file_get_contents($templatePath) : '';

        $template = [
            'id'         => (string) Str::uuid(),
            'name'       => EmailTemplateConst::NEWSLETTER_SUBSCRIBED,
            'subject'    => $appName . ' – You have successfully subscribed to our newsletter',
            'body'       => $body,
            'is_active'  => true,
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
        // Keep the template; no rollback needed.
    }
};

