<?php

namespace App\Services;

use App\Models\Blog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BlogTranslationService
{
    protected $openAI;

    public function __construct(OpenAIService $openAI)
    {
        $this->openAI = $openAI;
    }

    /**
     * Translate a single blog for given locale.
     */
    public function translateBlog(Blog $blog, string $locale, array $fields = []): Blog
    {
        DB::beginTransaction();
        try {
            $translation = $blog->translations()->where('locale', $locale)->first();

            if (!$translation) {
                $translation = $blog->translations()->create([
                    'locale' => $locale,
                    'literals' => []
                ]);
            }

            // Determine fields to translate
            $translatable = $fields ?: ['title', 'summary', 'content'];

            $data = [];

            foreach ($translatable as $field) {
                $english = $blog->{$field};

                // Avoid re-translation if already exists
                $existing = $translation->literals[$locale][$field] ?? null;

                // Only translate if empty OR manually changed
                if (!$existing || $existing !== $translation->literals[$locale][$field] ?? null) {
                    $data[$field] = $this->openAI->translate($english, $locale);
                }
            }

            // Merge translation
            $translation->literals = array_merge(
                $translation->literals ?? [],
                [$locale => $data]
            );

            $translation->save();

            DB::commit();
            return $blog;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Blog Translation Error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Bulk translation for multiple blogs.
     */
    public function bulkTranslate(array $blogIds, string $locale, array $fields = [])
    {
        $blogs = Blog::whereIn('id', $blogIds)->get();
        foreach ($blogs as $blog) {
            $this->translateBlog($blog, $locale, $fields);
        }

        return $blogs;
    }

    public function handleAutoTranslations(Blog $blog, array $publishLanguages)
    {
        $baseFields = [
            'title'   => $blog->title,
            'summary' => $blog->summary,
            'content' => $blog->content,
        ];

        // Get or create translation container
        $translation = $blog->translations()->first();
        if (!$translation) {
            $translation = $blog->translations()->create(['literals' => []]);
        }

        $existing = $translation->literals ?? [];

        /**
         * 1️⃣ Always store English directly (base language)
         */
        $existing['en'] = $baseFields;

        /**
         * 2️⃣ Detect other languages that need translation
         */
        $languagesToTranslate = [];

        foreach ($publishLanguages as $loc) {
            if ($loc === 'en') continue; // Skip EN always

            if (!isset($existing[$loc])) {
                $languagesToTranslate[] = $loc;
                continue;
            }

            // Check if English changed → requires fresh translation
            foreach ($baseFields as $field => $value) {
                if (($existing['en'][$field] ?? null) !== $value) {
                    $languagesToTranslate[] = $loc;
                    break;
                }
            }
        }

        if (!empty($languagesToTranslate)) {
            $openai = app(OpenAIService::class);

            // Only translate needed languages
            $translated = $openai->translateBlogFieldsBulk($baseFields, $languagesToTranslate);

            // Merge translations
            foreach ($translated as $loc => $data) {
                $existing[$loc] = $data;
            }
        }

        // Save merged literals
        $translation->literals = $existing;
        $translation->save();

        return $translation;
    }

    public function handleAutoTranslationsOnUpdate(
        Blog $blog,
        array $publishLanguages,
        array $originalFields,
        array $updatedFields
    ) {
        $baseFields = $updatedFields;
        // Existing translations container
        $translation = $blog->translations()->first();
        $existing = $translation->literals ?? [];

        /**
         * Always store English directly (base language)
         */
        $existing['en'] = $baseFields;

        /**
         * Detect other languages that need translation
         */
        $languagesToTranslate = [];

        foreach ($publishLanguages as $loc) {
            if ($loc === 'en') continue;

            $needsUpdate = false;

            // Compare original English with updated English
            foreach ($updatedFields as $field => $newValue) {
                $oldValue = $originalFields[$field] ?? null;

                if ($newValue !== $oldValue) {
                    $needsUpdate = true;
                    break;
                }
            }

            if (!isset($existing[$loc]) || $needsUpdate) {
                $languagesToTranslate[] = $loc;
            }
        }

        if (!empty($languagesToTranslate)) {
            $openai = app(OpenAIService::class);

            // Only translate needed languages
            $translated = $openai->translateBlogFieldsBulk($baseFields, $languagesToTranslate);

            // Merge translations
            foreach ($translated as $loc => $data) {
                $existing[$loc] = $data;
            }
        }

        // Save merged literals
        $translation->literals = $existing;
        $translation->save();

        return $translation;
    }
}
