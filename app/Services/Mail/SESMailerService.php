<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Mail;

class SESMailerService implements MailerContract
{
    protected TemplateRenderer $renderer;

    public function __construct(TemplateRenderer $renderer)
    {
        $this->renderer = $renderer;
    }

    public function send(string $to, string $templateName, array $data, array $attachments = []): bool
    {
        $template = $this->renderer->render($templateName, $data);

        Mail::html($template['body'], function ($message) use ($to, $template, $attachments) {
            $message->to($to)
                ->subject($template['subject']);

            foreach ($attachments as $att) {
                $content = $att['content'] ?? '';
                $filename = $att['filename'] ?? 'attachment';
                $mime = $att['mime'] ?? 'application/octet-stream';
                $message->attachData($content, $filename, ['mime' => $mime]);
            }
        });

        return true;
    }
}
