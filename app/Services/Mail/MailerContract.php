<?php

namespace App\Services\Mail;

interface MailerContract
{
    /**
     * Send a raw email with subject and body.
     *
     * @param string $to Recipient email
     * @param string $templateName Email template name
     * @param array $data Template data
     * @param array $attachments Optional. Each item: ['content' => string, 'filename' => string, 'mime' => string]
     */
    public function send(string $to, string $templateName, array $data, array $attachments = []): bool;
}
