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

        $templatePath = base_path('html-mailTemplates/CreatorRequestReceivedTemplate.html');
        $body = is_file($templatePath) ? file_get_contents($templatePath) : '';

        $template = [
            'id'         => (string) Str::uuid(),
            'name'       => EmailTemplateConst::CREATOR_REQUEST_RECEIVED,
            'subject'    => $appName . ' – We received your creator access request',
            'body'       => $body,
            'is_active'  => true,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        EmailTemplate::updateOrCreate(
            ['name' => EmailTemplateConst::CREATOR_REQUEST_RECEIVED],
            $template
        );
    }

    public function down(): void
    {
        EmailTemplate::where('name', EmailTemplateConst::CREATOR_REQUEST_RECEIVED)->delete();
    }
};

