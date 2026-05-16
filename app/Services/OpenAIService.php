<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;
use OpenAI;

class OpenAIService
{
    protected $client;

    public function __construct()
    {
        $this->client = OpenAI::client(config('services.openai.key'));
    }

    /**
     * Translate text into given locale using GPT.
     */
    public function translate(string $text, string $locale): ?string
    {
        try {
            if (empty($text)) return null;

            $prompt = "Translate the following text into {$locale}:\n\n{$text}";

            $response = $this->client->chat()->create([
                'model' => 'gpt-4o-mini',
                'messages' => [
                    ['role' => 'system', 'content' => 'You are a translation engine. Return only translated text.'],
                    ['role' => 'user', 'content' => $prompt],
                ]
            ]);

            return trim($response['choices'][0]['message']['content'] ?? '');
        } catch (Exception $e) {
            Log::error("OpenAI Translation Error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Bulk translate multiple fields.
     */
    public function translateFields(array $fields, string $locale): array
    {
        $translated = [];

        foreach ($fields as $field => $value) {
            $translated[$field] = $this->translate($value, $locale);
        }

        return $translated;
    }

    /**
     * Smart translation using bulk OpenAI call.
     * Accepts multiple languages + multiple fields.
     */
    public function translateBlogFieldsBulk(array $fields, array $locales): array
    {
        $prompt = $this->buildBulkPrompt($fields, $locales);

        try {
            $response = $this->client->chat()->create([
                'model' => 'gpt-4o-mini',
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'You are a translation engine. Return JSON only.'
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt
                    ],
                ]
            ]);

            $content = trim($response['choices'][0]['message']['content'] ?? '{}');
            Log::debug("OpenAI Bulk Translation Response: " . $content);

            return json_decode($content, true);
        } catch (Exception $e) {
            Log::error("OpenAI Bulk Translation Error: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Generic bulk translation for any module (Blog, Tournament, Game, etc.)
     *
     * @param array<string, string> $fields Field name => source text
     * @param array<string> $locales Target locales
     * @param array{preserve_html?: bool, context?: string} $options preserve_html (default true), context (e.g. 'blog','tournament')
     * @return array<string, array<string, string>> Locale => [field => translated_value]
     */
    public function translateContentBulk(array $fields, array $locales, array $options = []): array
    {
        $preserveHtml = $options['preserve_html'] ?? true;
        $context = $options['context'] ?? 'content';
        $prompt = $this->buildGenericBulkPrompt($fields, $locales, $preserveHtml, $context);

        try {
            $response = $this->client->chat()->create([
                'model' => 'gpt-4o-mini',
                'messages' => [
                    ['role' => 'system', 'content' => 'You are a translation engine. Return JSON only.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
            ]);

            $content = trim($response['choices'][0]['message']['content'] ?? '{}');
            Log::debug('OpenAI translateContentBulk response', ['len' => strlen($content)]);

            $decoded = json_decode($content, true);
            return is_array($decoded) ? $decoded : [];
        } catch (Exception $e) {
            Log::error('OpenAI translateContentBulk Error: ' . $e->getMessage());
            return [];
        }
    }

    private function buildGenericBulkPrompt(array $fields, array $locales, bool $preserveHtml, string $context): string
    {
        $htmlRules = $preserveHtml
            ? "1. DO NOT remove or modify ANY HTML tags.\n2. Only translate visible text INSIDE HTML tags.\n3. Preserve all HTML structure."
            : "1. Translate plain text. No special HTML handling.";
        $localesStr = implode(', ', $locales);
        $codesHint = 'Use exactly these locale codes as the top-level JSON keys: ' . $localesStr . '.';
        return "Translate the following {$context} fields into: {$localesStr}.\n\nRULES:\n{$htmlRules}\n\n{$codesHint}\nReturn VALID JSON only, e.g. {\"it\":{\"field\":\"value\"}, \"ro\":{\"field\":\"value\"}}.\n\nSource:\n"
            . json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * Create prompt for batch translation.
     */
    private function buildBulkPrompt(array $fields, array $locales): string
    {
        return "
Translate ONLY the text content of the following blog fields into these languages: " . implode(', ', $locales) . ".

IMPORTANT RULES (MUST FOLLOW EXACTLY):

1. DO NOT remove or modify ANY HTML tags.
2. DO NOT add new HTML tags.
3. DO NOT convert HTML to plain text.
4. DO NOT add line breaks that are not present in the HTML.
5. DO NOT remove <p>, <h3>, <br>, <strong>, <i>, &nbsp; or any other HTML elements.
6. DO NOT modify attributes, classes, inline styles, or structure.
7. Only translate visible text INSIDE the HTML tags.
8. Return the result as VALID JSON ONLY.

Example output structure:
{
  \"es\": {
    \"title\": \"Ejemplo de título del blog en español\",
    \"summary\": \"Un breve resumen del contenido del blog en español.\",
    \"content\": \"<h3>🎵 El poder de la música en VR: bandas sonoras que transforman la experiencia</h3><p>La música juega un <strong>papel crucial en la inmersión en VR</strong>. Una banda sonora bien elaborada puede elevar incluso momentos simples del juego en experiencias emocionales e inolvidables, guiando tu ritmo y estado de ánimo dentro del mundo virtual.</p><p>&nbsp;</p><h3>🌟 Bandas sonoras destacadas de VR</h3><p><strong>• </strong><i><strong>Echo Drift</strong></i><br>Una mezcla cambiante de <strong>texturas sci-fi ambientales</strong> que evolucionan mientras avanzas, intensificando la tensión, la calma y el misterio.</p><p><strong>• </strong><i><strong>Blade Rhythm VR</strong></i><br>Una banda sonora llena de energía basada en <strong>ritmos sincronizados con tus movimientos</strong>, haciendo que cada golpe y acción se sientan fluidos y satisfactorios.</p><p><strong>• </strong><i><strong>Solara</strong></i><br>Una <strong>partitura orquestal cinematográfica</strong> que enriquece la exploración y aumenta la profundidad emocional del entorno.</p><p>&nbsp;</p><h3>🎧 Audio dinámico: el futuro del sonido en VR</h3><p>Las bandas sonoras de VR están volviéndose más <strong>adaptativas y reactivas</strong>, respondiendo en tiempo real a las acciones del jugador y los elementos del entorno. Esta conexión dinámica potencia la inmersión.</p><p>&nbsp;</p><h3>✨ Mejora tu experiencia en VR</h3><p>Si quieres llevar tus sesiones de VR al siguiente nivel, <strong>explora estas bandas sonoras inolvidables</strong>. Podrían transformar por completo tu conexión con los mundos virtuales.</p>\"
  }
}

Now translate these fields:
" . json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * Analyze forum content for moderation.
     *
     * @param string $title
     * @param string|null $body
     * @return array{decision: string, reason: string}
     */
    public function moderateContent(string $title, ?string $body = null, array $tags = []): array
    {
        try {
            // Build content with title, body, and tags
            $contentParts = [
                trim($title),
                trim($body ?? ''),
            ];
            if (!empty($tags)) {
                $contentParts[] = 'Tags: ' . implode(', ', $tags);
            }

            $content = trim(implode("\n", array_filter($contentParts)));

            if ($content === '') {
                return [
                    'decision' => 'rejected',
                    'reason'   => 'Empty or non-actionable content'
                ];
            }

            $prompt = <<<PROMPT
You are an AI content moderation system for a community forum.

Analyze the following forum post content (title and body).

You MUST classify the content into EXACTLY ONE of the following categories:
- approved
- pending_review
- rejected

### Classification Rules (STRICT)

1. approved
- Normal, safe, and relevant discussion
- No spam, abuse, violence, hate, adult, or illegal content

2. pending_review
- Possible or suspected spam
- Harassment or abusive language (non-explicit)
- Mild or non-graphic violence
- Hate-related, adult, or sensitive content
- Political manipulation or sensitive political topics
- Any content that is ambiguous or context-dependent

3. rejected
- Explicit or graphic violence
- Hate speech or discrimination against protected groups
- Sexual exploitation or explicit sexual content
- Encouragement or promotion of self-harm or suicide
- Promotion of illegal activities

### Important Constraints
- Choose ONE category only.
- When unsure, default to "pending_review".
- Do NOT provide moral commentary.
- Do NOT suggest edits.
- Do NOT explain policies.
- Be conservative and safety-focused.

### Output Format (MANDATORY)
Return VALID JSON ONLY in the following format:

{
  "decision": "approved | pending_review | rejected",
  "reason": "Short, clear explanation (max 20 words)"
}

### Forum Post Content
"""
{$content}
"""
PROMPT;

            $response = $this->client->chat()->create([
                'model' => 'gpt-4o-mini',
                'temperature' => 0.1,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'You are a strict JSON-only content moderation engine.'
                    ],
                    [
                        'role' => 'user',
                        'content' => $prompt
                    ],
                ],
            ]);

            $raw = trim($response['choices'][0]['message']['content'] ?? '{}');

            Log::debug('AI Moderation Raw Response', ['response' => $raw]);

            $decoded = json_decode($raw, true);

            // Safety fallback
            if (
                !is_array($decoded) ||
                !isset($decoded['decision'], $decoded['reason']) ||
                !in_array($decoded['decision'], ['approved', 'pending_review', 'rejected'], true)
            ) {
                return [
                    'decision' => 'pending_review',
                    'reason'   => 'Invalid AI response format'
                ];
            }

            return [
                'decision' => $decoded['decision'],
                'reason'   => $decoded['reason'],
            ];
        } catch (\Throwable $e) {
            Log::error('AI Moderation Failed', [
                'error' => $e->getMessage()
            ]);

            // Fail-safe: never auto-approve on error
            return [
                'decision' => 'pending_review',
                'reason'   => 'AI moderation error'
            ];
        }
    }
}
