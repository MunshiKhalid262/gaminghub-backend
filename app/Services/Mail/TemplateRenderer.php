<?php

namespace App\Services\Mail;

use App\Models\EmailTemplate;

class TemplateRenderer
{
    /**
     * Render an email template by name with dynamic data.
     *
     * @param string $templateName
     * @param array $data
     * @return array ['subject' => string, 'body' => string]
     *
     * @throws \Exception if template not found or inactive
     */
    public function render(string $templateName, array $data): array
    {
        $template = EmailTemplate::with('translations')->where('name', $templateName)
            ->where('is_active', true)
            ->first();

        if (!$template) {
            throw new \Exception("Email template '{$templateName}' not found or inactive.");
        }

        $template = \App\Helpers\TranslationHelper::applyToModels($template);

        $subject = $this->replacePlaceholders($template->subject, $data);
        $body = $this->replacePlaceholders($template->body, $data);

        return [
            'subject' => $subject,
            'body' => $body,
        ];
    }

    /**
     * Replace placeholders in the template with provided data.
     *
     * Example: "Hello {{name}}" with ['name' => 'John'] → "Hello John"
     */
    private function replacePlaceholders(string $text, array $data): string
    {
        foreach ($data as $key => $value) {
            $text = str_replace('{{' . $key . '}}', $value, $text);
        }
        return $text;
    }
}
